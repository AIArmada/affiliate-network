<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class VerifiedManagedCorrection
{
    public function __construct(
        public string $provider,
        public string $providerCorrectionId,
        public string $originalProvider,
        public string $originalProviderEventId,
        public string $scopeReference,
        public string $externalReference,
        public string $eventType,
        public string $correctionReference,
        public string $operation,
        public int $previousRevenueMinor,
        public int $newRevenueMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
    ) {
        if (mb_trim($provider) === '' || mb_strlen($provider) > 120
            || mb_trim($providerCorrectionId) === '' || mb_strlen($providerCorrectionId) > 255
            || mb_trim($originalProvider) === '' || mb_strlen($originalProvider) > 120
            || mb_trim($originalProviderEventId) === '' || mb_strlen($originalProviderEventId) > 255
            || ! in_array($operation, ['adjust', 'reverse'], true)
            || $previousRevenueMinor < 0 || $newRevenueMinor < 0
            || ($operation === 'reverse' && $newRevenueMinor !== 0)
            || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('Invalid verified managed source correction.');
        }
    }

    public function key(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->providerCorrectionId], JSON_THROW_ON_ERROR));
    }

    public function assertMatches(NetworkLegSnapshot $leg, string $correctionReference, string $operation, int $previousRevenueMinor, int $newRevenueMinor): void
    {
        if ($leg->managedProgramId === null || $leg->siteId !== $this->scopeReference
            || $leg->externalReference !== $this->externalReference || $leg->eventType !== $this->eventType
            || ($leg->metadata['source_event_evidence']['provider'] ?? null) !== $this->originalProvider
            || ($leg->metadata['source_event_evidence']['provider_event_id'] ?? null) !== $this->originalProviderEventId
            || $this->correctionReference !== $correctionReference || $this->operation !== $operation
            || $this->previousRevenueMinor !== $previousRevenueMinor || $this->newRevenueMinor !== $newRevenueMinor
            || $leg->revenueCurrency !== $this->currency || $leg->occurredAt === null
            || $this->occurredAt->startOfSecond()->lt($leg->occurredAt->startOfSecond())
            || $this->occurredAt->gt(CarbonImmutable::now()->addMinutes(5))) {
            throw new InvalidArgumentException('Managed correction evidence does not match the commercial event and net revenue.');
        }
    }

    public function assertReplay(NetworkLegSnapshot $leg, string $correctionReference, string $operation, mixed $recorded): void
    {
        $this->assertMatches($leg, $correctionReference, $operation, $this->previousRevenueMinor, $this->newRevenueMinor);

        if (! is_array($recorded)) {
            throw new InvalidArgumentException('Recorded correction evidence is missing.');
        }

        foreach ($this->toArray() as $key => $value) {
            if (($recorded[$key] ?? null) !== $value) {
                throw new InvalidArgumentException('Replay conflicts with recorded correction evidence.');
            }
        }
    }

    /** @return array{provider: string, provider_correction_id: string, original_provider: string, original_provider_event_id: string, correction_reference: string, operation: string, previous_revenue_minor: int, new_revenue_minor: int, currency: string, occurred_at: string} */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'provider_correction_id' => $this->providerCorrectionId,
            'original_provider' => $this->originalProvider,
            'original_provider_event_id' => $this->originalProviderEventId,
            'correction_reference' => $this->correctionReference,
            'operation' => $this->operation,
            'previous_revenue_minor' => $this->previousRevenueMinor,
            'new_revenue_minor' => $this->newRevenueMinor,
            'currency' => $this->currency,
            'occurred_at' => $this->occurredAt->utc()->startOfSecond()->toIso8601String(),
        ];
    }
}
