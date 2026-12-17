<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

final readonly class CreatorEarningsBreakdown
{
    public function __construct(
        public string $siteId,
        public string $offerId,
        public PayoutOperator $payoutOperator,
        public string $currency,
        public int $obligations,
        public int $netPayoutMinor,
        public int $verifiedPaidMinor,
        public int $outstandingMinor,
    ) {}
}
