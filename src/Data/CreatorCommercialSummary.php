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
    ) {}
}
