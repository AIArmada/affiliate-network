<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use Carbon\CarbonImmutable;

interface CatalogApi
{
    public function findOfferUnscoped(string $offerId): ?OfferRecord;

    /**
     * @param  list<string>  $offerIds
     * @return array<string, string>
     */
    public function offerNamesUnscoped(array $offerIds): array;

    public function lockOfferUnscoped(string $offerId, int $connectionId): ?OfferRecord;

    public function findCreativeUnscoped(string $creativeId): ?CreativeRecord;

    public function findPublicOffer(string $offerId): ?OfferRecord;

    public function wasOfferActiveAt(string $offerId, CarbonImmutable $at): bool;

    public function evaluateRestrictions(OfferRecord $offer, RestrictionContext $context): ?string;

    /**
     * @return array<string, mixed>|null
     */
    public function evaluateActivePromotion(OfferRecord $offer, CarbonImmutable $at): ?array;

    public function deleteOffersForSite(string $siteId): void;

    public function fallbackUrlForOffer(string $offerId): ?string;

    public function countPublishedOffersUnscoped(): int;

    public function findHostManualOfferForSite(string $siteId): ?OfferRecord;

    public function createHealthProbeOffer(string $siteId): OfferRecord;
}
