<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Api;

use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use Carbon\CarbonImmutable;

interface LedgerApi
{
    public function isOfferCapped(string $offerId, ?string $affiliateId = null, int $proposedPayoutMinor = 0): ?string;

    public function lockAcceptedCommercialLeg(string $legId, int $connectionIdentity): ?NetworkLegSnapshot;

    public function lockCommercialCorrection(string $legId, string $affiliateId, ?string $adjustmentReference, int $connectionIdentity): ?NetworkLegSnapshot;

    public function findLegByIdempotencyKeyUnscoped(string $idempotencyKey): ?NetworkLegSnapshot;

    public function findLocalOrderLegUnscoped(string $localOrderId): ?NetworkLegSnapshot;

    public function findLegByLinkOrCouponUnscoped(
        ?string $linkId,
        ?string $couponCode,
        string $externalReference,
        string $eventType = 'purchase',
        ?string $siteId = null,
        ?string $offerId = null,
    ): ?NetworkLegSnapshot;

    /**
     * @param  array<int, string>  $offerIds
     * @return array<string, array{conversions: int, reversed: int, payout_by_currency: array<string, int>, revenue_by_currency: array<string, int>}>
     */
    public function offerConversionMetrics(array $offerIds, CarbonImmutable $since): array;

    public function countPendingLegsUnscoped(): int;

    public function countIssuedStatementsUnscoped(): int;
}
