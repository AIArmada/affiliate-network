<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class NetworkLegSnapshot
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $id,
        public ?string $linkId,
        public string $offerId,
        public ?string $siteId,
        public string $affiliateId,
        public ?string $linkCode,
        public int $revenueMinor,
        public ?string $revenueCurrency,
        public int $commissionMinor,
        public string $commissionCurrency,
        public int $feeMinor,
        public int $feeBp,
        public int $payoutMinor,
        public ?int $tierRateBp,
        public ?int $tierMinVolumeMinor,
        public string $externalReference,
        public string $eventType,
        public LegStatus $status,
        public ?CarbonImmutable $locksAt,
        public ?CarbonImmutable $lockedAt,
        public ?CarbonImmutable $fulfilledAt,
        public ?string $statementId,
        public ?string $couponCode,
        public ?string $subId,
        public ?string $subId2,
        public ?string $subId3,
        public PayoutOperator $payoutOperator,
        public array $metadata = [],
        public ?CarbonImmutable $occurredAt = null,
        public ?string $managedProgramId = null,
        public ?string $canonicalTrackingLinkId = null,
        public ?string $verifiedClickId = null,
        public ?CarbonImmutable $verifiedClickedAt = null,
        public ?string $canonicalPromotionCodeId = null,
        public ?string $redemptionReference = null,
        public ?string $participationGrantId = null,
        public ?CarbonImmutable $participationAcceptedAt = null,
        public ?string $localOrderId = null,
        public ?string $agreementId = null,
        public ?int $agreementVersion = null,
        public ?string $settlementResponsibility = null,
        public int $paymentTermsDays = 0,
    ) {}
}
