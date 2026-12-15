<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\EntryPoints\Http\Middleware;

use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferLinkRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class TrackNetworkLinkCookie
{
    public function __construct(
        private readonly AttributionApi $attribution,
        private readonly CatalogApi $catalog,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('affiliate-network.cookies.enabled', true) || $this->shouldRespectDoNotTrack($request)) {
            return $next($request);
        }

        $cookieName = (string) config('affiliate-network.cookies.name', 'affiliate_network_link');
        $existingCookie = $request->cookie($cookieName);
        $existingCookie = is_string($existingCookie) ? $existingCookie : null;

        $incomingCode = $this->resolveLinkCode($request);

        if ($incomingCode === null) {
            return $this->handleCookieOnly($request, $next, $existingCookie);
        }

        $link = $this->attribution->findLinkBySlugUnscoped($incomingCode, true);

        if (! $link instanceof OfferLinkRecord || $link->isExpired
            || ! $this->catalog->wasOfferActiveAt($link->offerId, CarbonImmutable::now())) {
            return $next($request);
        }

        $offer = $this->catalog->findOfferUnscoped($link->offerId);
        $clickId = null;
        $touch = CarbonImmutable::now();

        if ($offer?->managedProgramId !== null) {
            $candidate = $request->query('an_click');
            if (! is_string($candidate)) {
                return $next($request);
            }

            $verified = $this->attribution->verifiedManagedLinkTouch($link, $candidate);

            if ($verified === null || ! $this->validManagedTouch($link, $verified)) {
                return $next($request);
            }

            $clickId = $candidate;
            $touch = $verified;
        }

        $subIds = $this->captureSubIds($request);
        $clickedAt = $touch->toIso8601String();
        $snapshot = $this->snapshot($link, $clickedAt, $subIds, $clickId);
        $cookieValue = $this->buildCookieValue($link, $clickedAt, $subIds, $clickId);

        $this->persistAttributionSnapshot($snapshot, true);

        $response = $next($request);
        $this->setCookie($response, $cookieName, $cookieValue);

        return $response;
    }

    private function handleCookieOnly(Request $request, Closure $next, ?string $existingCookie): Response
    {
        $payload = AttributionCookie::parse($existingCookie);

        if ($payload === null) {
            return $next($request);
        }

        $link = $this->attribution->findLinkBySlugUnscoped($payload['code'], true);

        if (! $link instanceof OfferLinkRecord
            || $link->isExpired
            || $link->affiliateId !== $payload['affiliate_id']
            || $link->offerId !== $payload['offer_id']
            || ! $this->catalog->wasOfferActiveAt($link->offerId, CarbonImmutable::now())) {
            return $next($request);
        }

        $offer = $this->catalog->findOfferUnscoped($link->offerId);

        if ($offer?->managedProgramId !== null) {
            $verified = $payload['click_id'] === null ? null : $this->attribution->verifiedManagedLinkTouch($link, $payload['click_id']);

            if ($verified === null || $verified->toIso8601String() !== $payload['clicked_at'] || ! $this->validManagedTouch($link, $verified)) {
                return $next($request);
            }
        }

        $snapshot = $this->snapshot($link, $payload['clicked_at'], ['sub1' => $payload['sub1'], 'sub2' => $payload['sub2'], 'sub3' => $payload['sub3']], $payload['click_id']);

        if ($this->cartSnapshotMatches($snapshot)) {
            return $next($request);
        }

        $this->persistAttributionSnapshot($snapshot, false);

        return $next($request);
    }

    private function validManagedTouch(OfferLinkRecord $link, CarbonImmutable $touch): bool
    {
        $now = CarbonImmutable::now();
        $days = $this->catalog->findOfferUnscoped($link->offerId)?->cookieDays;
        $minutes = $days === null ? (int) config('affiliate-network.cookies.ttl_minutes', 43200) : $days * 1440;

        return $touch->lte($now) && ($minutes <= 0 || $touch->addMinutes($minutes)->gte($now))
            && $this->catalog->wasOfferActiveAt($link->offerId, $touch);
    }

    private function resolveLinkCode(Request $request): ?string
    {
        $configuredKeys = (array) config('affiliate-network.cookies.query_parameters', ['anl']);
        $primaryKey = (string) config('affiliate-network.links.parameter', 'anl');
        $keys = array_values(array_unique([...$configuredKeys, $primaryKey]));

        foreach ($keys as $key) {
            $value = $request->query($key);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array{sub1: string|null, sub2: string|null, sub3: string|null}
     */
    private function captureSubIds(Request $request): array
    {
        $bounded = static function (mixed $value): ?string {
            if (! is_string($value) || $value === '') {
                return null;
            }

            return mb_substr($value, 0, 255);
        };

        return [
            'sub1' => $bounded($request->query('sub1')),
            'sub2' => $bounded($request->query('sub2')),
            'sub3' => $bounded($request->query('sub3')),
        ];
    }

    /**
     * @param  array{sub1: string|null, sub2: string|null, sub3: string|null}  $subIds
     */
    private function buildCookieValue(OfferLinkRecord $link, string $clickedAt, array $subIds, ?string $clickId): string
    {
        return AttributionCookie::encode([
            'code' => (string) $link->slug,
            'affiliate_id' => $link->affiliateId,
            'offer_id' => $link->offerId,
            'clicked_at' => $clickedAt,
            'click_id' => $clickId,
            'sub1' => $subIds['sub1'],
            'sub2' => $subIds['sub2'],
            'sub3' => $subIds['sub3'],
        ]);
    }

    /**
     * @param  array{sub1: string|null, sub2: string|null, sub3: string|null}  $subIds
     * @return array<string, mixed>
     */
    private function snapshot(OfferLinkRecord $link, string $clickedAt, array $subIds, ?string $clickId): array
    {
        return AttributionCookie::sign([
            'link_code' => (string) $link->slug,
            'affiliate_id' => $link->affiliateId,
            'offer_id' => $link->offerId,
            'site_id' => $link->siteId,
            'clicked_at' => $clickedAt,
            'click_id' => $clickId,
            'sub1' => $subIds['sub1'],
            'sub2' => $subIds['sub2'],
            'sub3' => $subIds['sub3'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function cartSnapshotMatches(array $snapshot): bool
    {
        $cart = $this->currentCart();

        if ($cart === null) {
            return false;
        }

        $stored = $cart->getMetadata('network_attribution');

        return is_array($stored)
            && is_string($stored['signature'] ?? null)
            && is_string($snapshot['signature'] ?? null)
            && hash_equals($stored['signature'], $snapshot['signature']);
    }

    /**
     * @param  array<string, mixed>  $attribution
     */
    private function persistAttributionSnapshot(array $attribution, bool $isNewReferral): void
    {
        $cart = $this->currentCart();

        if ($cart === null) {
            return;
        }

        if (! $isNewReferral && $cart->getMetadata('network_attribution') === $attribution) {
            return;
        }

        $cart->setMetadata('network_attribution', $attribution);
    }

    private function currentCart(): ?Cart
    {
        $contract = CartManagerInterface::class;

        if (! interface_exists($contract) || ! app()->bound($contract)) {
            return null;
        }

        return app(CartManagerInterface::class)->getCurrentCart();
    }

    private function setCookie(Response $response, string $name, string $value): void
    {
        if ($name === '') {
            throw new InvalidArgumentException('Affiliate network cookie name must not be empty.');
        }

        $minutes = (int) config('affiliate-network.cookies.ttl_minutes', 60 * 24 * 30);

        $response->headers->setCookie(cookie(
            name: $name,
            value: $value,
            minutes: $minutes,
            path: (string) config('affiliate-network.cookies.path', '/'),
            domain: config('affiliate-network.cookies.domain'),
            secure: (bool) config('affiliate-network.cookies.secure', true),
            httpOnly: (bool) config('affiliate-network.cookies.http_only', true),
            raw: false,
            sameSite: (string) config('affiliate-network.cookies.same_site', 'lax'),
        ));
    }

    private function shouldRespectDoNotTrack(Request $request): bool
    {
        return (bool) config('affiliate-network.cookies.respect_dnt', false)
            && (string) $request->headers->get('DNT') === '1';
    }
}
