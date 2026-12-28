<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Extensions;

use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferLinkRecord;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ManagedPromotionEligibility;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\Links\Contracts\FallbackRedirectGateInterface;
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Data\LinkGateContext;
use Carbon\CarbonImmutable;

final class OfferLinkGate implements FallbackRedirectGateInterface, LinkGateInterface
{
    public function __construct(
        private readonly AttributionApi $attribution,
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
        private readonly EnrollmentApi $enrollments,
        private readonly LedgerApi $ledger,
        private readonly ManagedPromotionEligibility $managedEligibility,
    ) {}

    public function blockedReason(LinkGateContext $link): ?string
    {
        $networkSubject = $link->subjectType === (new AffiliateOfferLink)->getMorphClass();
        $offerLink = $networkSubject
            ? $this->attribution->findLinkByIdUnscoped((string) $link->subjectId)
            : $this->attribution->findManagedLinkByPublicIdUnscoped($link->id);

        if (! $offerLink instanceof OfferLinkRecord) {
            return $networkSubject ? 'link_unknown' : null;
        }

        if ($offerLink->linkId !== $link->id || (! $networkSubject && $offerLink->canonicalTrackingLinkId !== $link->subjectId)) {
            return 'link_unknown';
        }

        if (! $offerLink->isActive) {
            return 'link_inactive';
        }

        $offer = $this->catalog->findOfferUnscoped($offerLink->offerId);

        if (! $offer instanceof OfferRecord) {
            return 'offer_inactive';
        }

        if (! $offer->isActiveAt(CarbonImmutable::now())) {
            return 'offer_inactive';
        }

        if (! $this->sites->isVerified($offer->siteId)) {
            return 'site_unverified';
        }

        if (! $this->enrollments->allowsPromotionUnscoped($offer, $offerLink->affiliateId)) {
            return 'not_approved';
        }

        if (($offer->managedProgramId !== null && $offerLink->canonicalTrackingLinkId === null)
            || ! $this->managedEligibility->allows($offer->id, $offerLink->affiliateId, $offerLink->canonicalTrackingLinkId, $offerLink->canonicalTrackingLinkId === null ? null : $offerLink->linkId)) {
            return 'not_approved';
        }

        if ($this->ledger->isOfferCapped($offer->id, $offerLink->affiliateId, 0) !== null) {
            return 'offer_capped';
        }

        return $this->catalog->evaluateRestrictions($offer, $this->restrictionContext());
    }

    public function fallbackUrl(LinkGateContext $link, string $reason): ?string
    {
        $networkSubject = $link->subjectType === (new AffiliateOfferLink)->getMorphClass();
        $offerLink = $networkSubject
            ? $this->attribution->findLinkByIdUnscoped((string) $link->subjectId)
            : $this->attribution->findManagedLinkByPublicIdUnscoped($link->id);

        if (! $offerLink instanceof OfferLinkRecord || $offerLink->linkId !== $link->id
            || (! $networkSubject && $offerLink->canonicalTrackingLinkId !== $link->subjectId)) {
            return null;
        }

        if (in_array($reason, ['link_unknown', 'site_unverified'], true)) {
            return null;
        }

        $offer = $this->catalog->findOfferUnscoped($offerLink->offerId);

        if (! $offer instanceof OfferRecord || ! $this->sites->isVerified($offer->siteId)) {
            return null;
        }

        return $this->catalog->fallbackUrlForOffer($offerLink->offerId);
    }

    private function restrictionContext(): RestrictionContext
    {
        $country = null;
        $device = null;

        if (app()->bound('request')) {
            $request = request();

            if ($request->isFromTrustedProxy()) {
                $country = $request->headers->get('CF-IPCountry')
                    ?? $request->headers->get('X-Country-Code');
            }

            $device = self::deviceFromUserAgent((string) $request->userAgent());
        }

        return new RestrictionContext(
            country: is_string($country) && $country !== '' ? mb_strtoupper($country) : null,
            device: $device,
        );
    }

    private static function deviceFromUserAgent(string $userAgent): ?string
    {
        if ($userAgent === '') {
            return null;
        }

        if (preg_match('/iPad|Tablet|PlayBook|Silk|(Android(?!.*Mobile))/i', $userAgent) === 1) {
            return 'tablet';
        }

        if (preg_match('/Mobile|Android|iPhone|iPod|Windows Phone|BlackBerry|Opera Mini/i', $userAgent) === 1) {
            return 'mobile';
        }

        return 'desktop';
    }
}
