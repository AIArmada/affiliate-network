<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class VerifiedCreatorPayment
{
    public function __construct(
        public string $legId,
        public string $siteId,
        public string $affiliateId,
        public string $payerReference,
        public string $provider,
        public string $transactionId,
        public string $reference,
        public int $amountMinor,
        public string $currency,
        public CarbonImmutable $confirmedAt,
    ) {}

    public function key(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->transactionId], JSON_THROW_ON_ERROR));
    }

    public function matchesLeg(NetworkLegSnapshot $leg): bool
    {
        return $leg->payoutOperator === PayoutOperator::HostManual
            && $this->legId === $leg->id
            && $this->siteId === $leg->siteId
            && $this->affiliateId === $leg->affiliateId
            && $this->currency === $leg->commissionCurrency
            && $this->amountMinor > 0
            && $this->validIdentifier($this->payerReference)
            && $this->validIdentifier($this->provider)
            && $this->validIdentifier($this->transactionId)
            && $this->validIdentifier($this->reference)
            && $leg->occurredAt !== null
            && ! $this->confirmedAt->lt($leg->occurredAt)
            && ! $this->confirmedAt->isFuture();
    }

    private function validIdentifier(string $value): bool
    {
        return $value !== '' && mb_trim($value) === $value && mb_strlen($value) <= 255;
    }
}
