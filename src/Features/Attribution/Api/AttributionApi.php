<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface AttributionApi
{
    public function findLinkByIdUnscoped(string $linkId): ?OfferLinkRecord;

    public function findManagedLinkByPublicIdUnscoped(string $publicLinkId): ?OfferLinkRecord;

    public function verifiedManagedLinkTouch(OfferLinkRecord $link, string $clickId): ?CarbonImmutable;

    public function resolveLinkBySlug(string $slug): ?OfferLinkRecord;

    public function findLinkBySlugUnscoped(string $slug, bool $requireActive = false): ?OfferLinkRecord;

    public function findCouponForSite(string $siteId, string $code): ?OfferCouponRecord;

    public function resolveCouponForSite(string $siteId, string $code, ?CarbonImmutable $at = null): ?OfferCouponRecord;

    public function recordLinkCounters(string $linkId, int $revenueDeltaMinor, int $conversionDelta = 1): void;

    public function setLinkCounters(string $linkId, int $conversions, int $revenueMinor): void;

    /**
     * @return array{clicks: int, conversions: int, revenue: int, currency: string|null, conversion_rate: float, revenue_per_click: float}
     */
    public function linkStats(string $linkId): array;

    /**
     * @return list<string>
     */
    public function offerLinkIds(string $offerId): array;

    /**
     * @param  array<int, string>  $offerIds
     * @return array<string, array{clicks: int, conversions: int, revenue_minor: int}>
     */
    public function offerLinkTotals(array $offerIds): array;

    /**
     * Human clicks with recorded timestamps at or after $since, grouped by offer.
     *
     * @param  array<int, string>  $offerIds
     * @return array<string, int>
     */
    public function offerLinkClicksSince(array $offerIds, CarbonImmutable $since): array;

    public function deleteForOffer(string $offerId): void;

    /** @return list<array{currency: string|null, revenue: int, clicks: int, conversions: int}> */
    public function networkLinkTotalsUnscoped(): array;
}
