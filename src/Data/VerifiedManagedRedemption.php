<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class VerifiedManagedRedemption
{
    public function __construct(
        public string $provider,
        public string $providerRedemptionId,
        public string $evidenceReference,
        public string $promotionCodeId,
        public string $siteId,
        public string $programId,
        public string $affiliateId,
        public string $externalReference,
        public string $eventType,
        public int $revenueMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
        public CarbonImmutable $redeemedAt,
    ) {
        if (mb_trim($provider) === '' || mb_trim($providerRedemptionId) === '' || mb_trim($evidenceReference) === ''
            || mb_strlen($evidenceReference) > 120 || $revenueMinor < 0
            || preg_match('/^[A-Z]{3}$/D', $currency) !== 1
            || $redeemedAt->gt($occurredAt)) {
            throw new InvalidArgumentException('Invalid verified promotion redemption.');
        }
    }

    public function key(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->providerRedemptionId], JSON_THROW_ON_ERROR));
    }

    public function matches(string $promotionCodeId, string $siteId, string $programId, string $affiliateId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, CarbonImmutable $occurredAt): bool
    {
        return $this->promotionCodeId === $promotionCodeId
            && $this->siteId === $siteId
            && $this->programId === $programId
            && $this->affiliateId === $affiliateId
            && $this->externalReference === $externalReference
            && $this->eventType === $eventType
            && $this->revenueMinor === $revenueMinor
            && $currency !== null && $this->currency === mb_strtoupper($currency)
            && $this->occurredAt->startOfSecond()->equalTo($occurredAt->startOfSecond());
    }
}
