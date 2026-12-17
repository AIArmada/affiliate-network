<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class CreatorEarningsStatement
{
    /**
     * @param  list<CreatorObligationReconciliation>  $obligations
     */
    public function __construct(
        public string $affiliateId,
        public string $currency,
        public CarbonImmutable $periodStart,
        public CarbonImmutable $periodEnd,
        public int $openingOutstandingMinor,
        public int $earnedMinor,
        public int $reversedMinor,
        public int $verifiedPaidInPeriodMinor,
        public int $closingOutstandingMinor,
        public array $obligations,
        public int $openingOverpaidMinor = 0,
        public int $closingOverpaidMinor = 0,
    ) {}
}
