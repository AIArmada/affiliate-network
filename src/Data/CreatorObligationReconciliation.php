<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class CreatorObligationReconciliation
{
    /**
     * @param  list<string>  $paymentReferences
     */
    public function __construct(
        public string $legId,
        public string $siteId,
        public string $offerId,
        public string $affiliateId,
        public string $currency,
        public PayoutOperator $payoutOperator,
        public string $statusBucket,
        public int $commissionMinor,
        public int $netPayoutMinor,
        public int $verifiedPaidMinor,
        public int $outstandingMinor,
        public bool $partialPaid,
        public CarbonImmutable $occurredAt,
        public ?CarbonImmutable $fulfilledAt,
        public ?string $agreementId,
        public ?int $agreementVersion,
        public array $paymentReferences,
        public bool $paidEvidenceUnknown = false,
        public int $grossPaidMinor = 0,
        public int $refundedMinor = 0,
        public int $overpaidMinor = 0,
    ) {}
}
