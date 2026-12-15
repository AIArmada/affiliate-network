<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class NetworkConversionDraft
{
    public function __construct(
        public string $trackingRef,
        public string $offerId,
        public string $siteId,
        public string $affiliateId,
        public string $linkCode,
        public int $revenueMinor,
        public string $currency,
        public string $externalReference,
        public int $commissionMinor,
        public CarbonImmutable $occurredAt,
        /** @var array<string, mixed> */
        public array $metadata = [],
        public string $eventType = 'purchase',
        public ?string $managedProgramId = null,
        public ?string $canonicalTrackingLinkId = null,
        public ?string $canonicalPromotionCodeId = null,
        public ?string $participationGrantId = null,
        public ?string $acceptedLegId = null,
    ) {}
}
