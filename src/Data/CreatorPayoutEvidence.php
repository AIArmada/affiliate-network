<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class CreatorPayoutEvidence
{
    public function __construct(
        public ?string $legId,
        public string $externalReference,
        public int $amountMinor,
        public string $currency,
        public CarbonImmutable $paidAt,
        public string $reference,
    ) {}
}
