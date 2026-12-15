<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Exceptions\AffiliateProfileRequired;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Exceptions\RestrictionViolatedException;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferLinkRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordOrderAttribution;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLocalOrderLeg;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final class RecordProvisionalNetworkConversion
{
    public function __construct(
        private readonly AttributionApi $attribution,
        private readonly CatalogApi $catalog,
        private readonly RecordNetworkConversion $recordConversion,
        private readonly RecordOrderAttribution $orderAttribution,
        private readonly ResolveLocalOrderLeg $localOrderLeg,
    ) {}

    public function handle(CommissionAttributionRequired $event): void
    {
        if (! config('affiliate-network.checkout.enabled', false)) {
            return;
        }

        $order = $event->order;
        if ((new NetworkConversionLeg)->getConnection() !== $order->getConnection()) {
            throw new LogicException('Order and network commission attribution require a shared database connection.');
        }

        $metadata = is_array($order->metadata) ? $order->metadata : [];

        if (data_get($metadata, 'payment_data.affiliate_commission.strategy') === 'registration_lines') {
            return;
        }

        $stored = $metadata['network_attribution'] ?? null;

        if (is_array($stored) && is_string($stored['leg_id'] ?? null) && $stored['leg_id'] !== '') {
            $leg = $this->localOrderLeg->execute($order, $stored);
            $this->orderAttribution->writeTouch($order, $leg?->verified_clicked_at?->toIso8601String());

            return;
        }

        $attribution = $this->attributionFromOrder($metadata) ?? $this->attributionFromCookie();

        if ($attribution === null) {
            $this->orderAttribution->writeTouch($order, null);

            return;
        }

        $link = $this->attribution->findLinkBySlugUnscoped($attribution['code'], true);

        if (! $link instanceof OfferLinkRecord
            || $link->isExpired
            || $link->slug === null
            || $link->affiliateId !== $attribution['affiliate_id']
            || $link->offerId !== $attribution['offer_id']) {
            $this->orderAttribution->writeTouch($order, null);

            return;
        }

        $offer = $this->catalog->findOfferUnscoped($link->offerId);

        if ($offer?->managedProgramId === null || $order->paid_at === null || $attribution['click_id'] === null) {
            $this->orderAttribution->writeTouch($order, null);

            return;
        }

        $touch = $this->attribution->verifiedManagedLinkTouch($link, $attribution['click_id']);
        $occurredAt = CarbonImmutable::instance($order->paid_at)->startOfSecond();

        if ($touch === null || $touch->toIso8601String() !== $attribution['clicked_at']
            || ! $this->withinWindow($touch, $occurredAt, $offer->cookieDays)
            || ! $this->catalog->wasOfferActiveAt($link->offerId, $touch)) {
            $this->orderAttribution->writeTouch($order, null);

            return;
        }

        $this->orderAttribution->writeCandidate($order, [
            'link_code' => $link->slug,
            'affiliate_id' => $link->affiliateId,
            'offer_id' => $link->offerId,
            'site_id' => $link->siteId,
            'clicked_at' => $attribution['clicked_at'],
            'click_id' => $attribution['click_id'],
            'sub1' => $attribution['sub1'],
            'sub2' => $attribution['sub2'],
            'sub3' => $attribution['sub3'],
        ], $attribution['clicked_at']);

        try {
            $leg = $this->recordConversion->execute(
                offerId: $link->offerId,
                affiliateId: $link->affiliateId,
                revenueMinor: (int) ($order->grand_total ?? 0),
                currency: is_string($order->currency ?? null) ? $order->currency : null,
                externalReference: (string) ($order->order_number ?? $order->getKey()),
                eventType: 'purchase',
                status: LegStatus::Provisional,
                linkId: $link->id,
                linkCode: $link->slug,
                subId: $attribution['sub1'],
                subId2: $attribution['sub2'],
                subId3: $attribution['sub3'],
                occurredAt: $occurredAt,
                verifiedClickId: $attribution['click_id'],
                localOrderId: (string) $order->getKey(),
            );
        } catch (CommercialEventConflict $exception) {
            throw $exception;
        } catch (AffiliateProfileRequired | CapExceededException | InvalidArgumentException | RestrictionViolatedException) {
            $this->orderAttribution->writeTouch($order, null);

            return;
        }

        $this->orderAttribution->writeAttribution($order, [
            'link_code' => $link->slug,
            'link_id' => $link->id,
            'leg_id' => (string) $leg->getKey(),
            'affiliate_id' => $link->affiliateId,
            'offer_id' => $link->offerId,
            'site_id' => $link->siteId,
            'clicked_at' => $attribution['clicked_at'],
            'click_id' => $attribution['click_id'],
            'sub1' => $attribution['sub1'] ?? $link->subId,
            'sub2' => $attribution['sub2'] ?? $link->subId2,
            'sub3' => $attribution['sub3'] ?? $link->subId3,
        ]);
    }

    /**
     * @return array{code: string, affiliate_id: string, offer_id: string, clicked_at: string, click_id: string|null, sub1: string|null, sub2: string|null, sub3: string|null}|null
     */
    private function attributionFromCookie(): ?array
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        $cookieName = (string) config('affiliate-network.cookies.name', 'affiliate_network_link');
        $cookieValue = $request->cookie($cookieName);

        return AttributionCookie::parse(is_string($cookieValue) ? $cookieValue : null);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{code: string, affiliate_id: string, offer_id: string, clicked_at: string, click_id: string|null, sub1: string|null, sub2: string|null, sub3: string|null}|null
     */
    private function attributionFromOrder(array $metadata): ?array
    {
        $attribution = $metadata['network_attribution'] ?? null;

        if (! is_array($attribution)) {
            return null;
        }

        $linkCode = $attribution['link_code'] ?? null;
        $affiliateId = $attribution['affiliate_id'] ?? null;
        $offerId = $attribution['offer_id'] ?? null;
        $clickedAt = $attribution['clicked_at'] ?? null;
        $signature = $attribution['signature'] ?? null;
        $clickId = $attribution['click_id'] ?? null;

        if (! is_string($linkCode) || $linkCode === ''
            || ! is_string($affiliateId) || $affiliateId === ''
            || ! is_string($offerId) || $offerId === ''
            || ! is_string($clickedAt) || $clickedAt === ''
            || ! is_string($signature) || $signature === ''
            || ! is_string($clickId) || $clickId === '') {
            return null;
        }

        if (! AttributionCookie::verify($attribution)) {
            return null;
        }

        return [
            'code' => $linkCode,
            'affiliate_id' => $affiliateId,
            'offer_id' => $offerId,
            'clicked_at' => $clickedAt,
            'click_id' => $clickId,
            'sub1' => is_string($attribution['sub1'] ?? null) ? $attribution['sub1'] : null,
            'sub2' => is_string($attribution['sub2'] ?? null) ? $attribution['sub2'] : null,
            'sub3' => is_string($attribution['sub3'] ?? null) ? $attribution['sub3'] : null,
        ];
    }

    private function withinWindow(CarbonImmutable $clicked, CarbonImmutable $occurredAt, ?int $cookieDays): bool
    {
        if ($clicked->startOfSecond()->gt($occurredAt) || $occurredAt->gt(CarbonImmutable::now()->addMinutes(5))) {
            return false;
        }

        $hours = (int) config('affiliate-network.checkout.attribution_window_hours', 720);

        return ($hours <= 0 || $clicked->addHours($hours)->gte($occurredAt))
            && ($cookieDays === null || $cookieDays <= 0 || $clicked->addDays($cookieDays)->gte($occurredAt));
    }
}
