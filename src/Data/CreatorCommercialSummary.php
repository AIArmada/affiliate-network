<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

final readonly class CreatorCommercialSummary
{
    public function __construct(
        public string $currency,
        public int $pendingMinor,
        public int $unfulfilledMinor,
        public int $recordedFulfillmentMinor,
        public int $reversedMinor,
        public int $postFulfillmentReversalMinor,
        public int $verifiedHostPaidMinor,
        public int $payableMinor = 0,
        public int $ledgerFulfilledMinor = 0,
        public int $verifiedPaidMinor = 0,
        public int $outstandingMinor = 0,
        public int $partialPaidMinor = 0,
        public int $unmatchedPaymentMinor = 0,
        public int $duplicatePaymentCount = 0,
        public bool $paidEvidenceUnknown = false,
        public int $overpaidMinor = 0,
    ) {}
}
