<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class ExternalServiceSubject
{
    public function __construct(
        public string $operation,
        public string $siteId,
        public string $offerId,
        public string $affiliateId,
        public string $externalReference,
        public string $eventType,
        public string $operationReference,
        public int $previousRevenueMinor,
        public int $newRevenueMinor,
        public string $revenueCurrency,
        public int $previousCommissionMinor,
        public int $newCommissionMinor,
        public string $commissionCurrency,
        public ?string $evidenceReference,
        public ?string $linkId,
        public ?string $couponCode,
        public CarbonImmutable $originalOccurredAt,
        public ?string $originalEvidenceKey = null,
    ) {}

    public static function applies(string $eventType): bool
    {
        return in_array($eventType, ['service_paid', 'invoice_line_paid', 'deposit_paid', 'installment_paid', 'milestone_paid'], true);
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this, JSON_THROW_ON_ERROR));
    }
}
