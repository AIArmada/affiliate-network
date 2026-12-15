<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionLinks;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\AffiliateProfileGuard;
use AIArmada\AffiliateNetwork\Platform\DomainHostValidator;
use AIArmada\AffiliateNetwork\Platform\QueryParameters;
use AIArmada\Links\Actions\CreatePublicLink;
use AIArmada\Links\Models\Link;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final class CreateOfferLink
{
    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
        private readonly EnrollmentApi $enrollments,
        private readonly AffiliateProfileGuard $affiliateProfileGuard,
        private readonly AffiliateIdentityResolver $identities,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function execute(string $offerId, string $affiliateId, array $options = []): AffiliateOfferLink
    {
        $this->affiliateProfileGuard->assertCanWriteFor($affiliateId);

        $offer = $this->catalog->findOfferUnscoped($offerId);

        if (! $offer instanceof OfferRecord) {
            throw new RuntimeException('Offer not found.');
        }

        if (! $offer->isActiveAt(CarbonImmutable::now())) {
            throw new RuntimeException('Links can only be created for active offers.');
        }

        if (! $this->sites->isVerified($offer->siteId)) {
            throw new RuntimeException('Links can only be created for verified sites.');
        }

        if (! $this->enrollments->allowsPromotionUnscoped($offer, $affiliateId)) {
            throw new RuntimeException('Affiliate is not approved for this offer.');
        }

        $site = $this->sites->findByIdUnscoped($offer->siteId);

        if ($site === null) {
            throw new RuntimeException('Offer site not found.');
        }

        $connection = (new AffiliateOfferLink)->getConnection();

        if ($connection !== (new Link)->getConnection()) {
            throw new RuntimeException('Offer tracking links require a shared database connection.');
        }

        return $connection->transaction(function () use ($offer, $affiliateId, $options, $connection): AffiliateOfferLink {
            $this->affiliateProfileGuard->lockForWrite($affiliateId, spl_object_id($connection));

            $lockedOffer = $this->catalog->lockOfferUnscoped($offer->id, spl_object_id($connection));
            $lockedSite = $this->sites->lockSiteUnscoped($offer->siteId, spl_object_id($connection));

            if ($lockedOffer === null || $lockedSite === null || ! $lockedSite->isVerified()
                || $lockedOffer->siteId !== $lockedSite->id || $lockedOffer->managedProgramId !== $offer->managedProgramId
                || ! $lockedOffer->isActiveAt(CarbonImmutable::now())) {
                throw new RuntimeException('Promotion offer or site changed during issuance.');
            }

            if (! $this->enrollments->allowsPromotionUnscoped($lockedOffer, $affiliateId, spl_object_id($connection))) {
                throw new RuntimeException('Affiliate is not approved for this offer.');
            }

            $offer = $lockedOffer;
            $verifiedHost = $lockedSite->domain;
            $targetUrl = $this->resolveTargetUrl($offer, $verifiedHost, $options);

            $grantId = null;

            if ($offer->managedProgramId !== null) {
                if (! app()->bound(ManagedProgramCommission::class) || ! app()->bound(ManagedPromotionLinks::class)) {
                    throw AffiliatesNotInstalled::forFeature('managed promotion');
                }

                $grantId = app(ManagedProgramCommission::class)->assertEligible($offer->managedProgramId, $lockedSite->ownerType, $lockedSite->ownerId, $affiliateId, $offer->currency, CarbonImmutable::now(), spl_object_id($connection), $offer->siteId, $offer->id, $offer->payoutOperator->value);
            }

            $offerLink = AffiliateOfferLink::create([
                'offer_id' => $offer->id,
                'affiliate_id' => $affiliateId,
                'site_id' => $offer->siteId,
                'sub_id' => $options['sub_id'] ?? null,
                'sub_id_2' => $options['sub_id_2'] ?? null,
                'sub_id_3' => $options['sub_id_3'] ?? null,
                'currency' => $offer->currency,
                'is_active' => $options['is_active'] ?? true,
                'metadata' => $options['metadata'] ?? null,
            ]);

            if (! $offerLink->exists) {
                throw new RuntimeException('Offer tracking link creation was cancelled.');
            }

            $link = $this->createTrackedLink($offerLink, $offer, $affiliateId, $targetUrl, $options, $verifiedHost, $grantId);

            if (! $offerLink->forceFill(['link_id' => $link->getKey()])->save()) {
                throw new RuntimeException('Offer tracking link persistence was cancelled.');
            }
            $offerLink->refresh();
            $offerLink->setRelation('link', $link);

            return $offerLink;
        });
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveTargetUrl(OfferRecord $offer, string $domain, array $options): string
    {
        $requested = $options['target_url'] ?? null;

        if (is_string($requested) && $requested !== '' && ! $offer->allowDeepLinking) {
            throw new RuntimeException('Deep linking is disabled for this offer.');
        }

        $targetUrl = is_string($requested) && $requested !== ''
            ? $requested
            : ($offer->landingUrl ?? 'https://' . $domain . '/');

        if (! DomainHostValidator::isAllowedTargetUrl($targetUrl, $domain)) {
            throw new RuntimeException('Link target URL must belong to the verified site domain.');
        }

        return $targetUrl;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function createTrackedLink(
        AffiliateOfferLink $offerLink,
        OfferRecord $offer,
        string $affiliateId,
        string $targetUrl,
        array $options,
        string $verifiedHost,
        ?string $grantId,
    ): Link {
        Validator::make($options, [
            'link_style' => ['sometimes', 'string', 'in:short,branded'],
            'link_label' => ['nullable', 'string', 'max:60'],
        ])->validate();

        $style = $options['link_style'] ?? config('affiliate-network.links.default_style', 'short');
        $parameters = array_merge(
            QueryParameters::parse($options['custom_parameters'] ?? null),
            array_filter([
                'sub1' => $offerLink->sub_id,
                'sub2' => $offerLink->sub_id_2,
                'sub3' => $offerLink->sub_id_3,
            ]),
        );

        if ($offer->managedProgramId !== null) {
            $managed = app(ManagedPromotionLinks::class)->create(
                $affiliateId,
                $offer->managedProgramId,
                $targetUrl,
                $verifiedHost,
                (string) config('affiliate-network.links.parameter', 'anl'),
                [
                    'campaign' => mb_substr($offer->name, 0, 255),
                    'params' => $parameters,
                    'link_style' => $style,
                    'link_label' => $options['link_label'] ?? $offer->name,
                    'subject_type' => $offer->subjectType,
                    'subject_key' => $offer->subjectKey,
                    'origin' => 'marketplace',
                    'expires_at' => $options['expires_at'] ?? null,
                    'deactivated_at' => $offerLink->is_active ? null : CarbonImmutable::now(),
                    'sub_id' => $offerLink->sub_id,
                    'sub_id_2' => $offerLink->sub_id_2,
                    'sub_id_3' => $offerLink->sub_id_3,
                ],
                spl_object_id($offerLink->getConnection()),
                $grantId,
            );

            $offerLink->forceFill(['canonical_tracking_link_id' => $managed['trackingLinkId']]);

            return Link::query()->whereKey($managed['publicLinkId'])->firstOrFail();
        }

        $identity = $style === 'branded' ? $this->identities->findAccessible($affiliateId) : null;

        $link = CreatePublicLink::run([
            'name' => mb_substr(sprintf('%s / %s', $offer->name, mb_substr($affiliateId, 0, 8)), 0, 255),
            'destination_url' => $targetUrl,
            'parameters' => $parameters,
            'subject_type' => $offerLink->getMorphClass(),
            'subject_id' => (string) $offerLink->getKey(),
            'expires_at' => $options['expires_at'] ?? null,
        ], $style, $identity?->handle, $options['link_label'] ?? $offer->name, false, null, [
            (string) config('affiliate-network.links.parameter', 'anl'),
        ]);

        return $link;
    }
}
