<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class VerifiedManagedEvent
{
    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $siteId,
        public string $externalReference,
        public string $eventType,
        public int $revenueMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
        public ?CarbonImmutable $engineTouchAt,
        public ?string $networkClickId,
        public ?string $redemptionReference,
        public ?string $localOrderId = null,
        /** @var array{invoice_reference: string, line_reference: string, payment_allocation_reference: string, paid_minor: int, eligible_minor: int, line_eligible_minor: int}|null */
        public ?array $invoiceAllocation = null,
        public ?string $engineAttributionId = null,
    ) {
        if (mb_trim($provider) === '' || mb_strlen($provider) > 120
            || mb_trim($providerEventId) === '' || mb_strlen($providerEventId) > 255
            || ($localOrderId !== null && ! Str::isUuid($localOrderId))
            || ($engineAttributionId !== null && ! Str::isUuid($engineAttributionId))
            || $revenueMinor < 0 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1
            || ($engineTouchAt !== null && $engineTouchAt->startOfSecond()->gt($occurredAt))) {
            throw new InvalidArgumentException('Invalid verified managed source event.');
        }
    }

    public function key(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->providerEventId], JSON_THROW_ON_ERROR));
    }

    public function assertMatches(string $siteId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, CarbonImmutable $occurredAt, ?string $clickId, ?string $redemptionReference): void
    {
        if ($this->siteId !== $siteId || $this->externalReference !== $externalReference || $this->eventType !== $eventType
            || $this->revenueMinor !== $revenueMinor || $currency === null || $this->currency !== mb_strtoupper($currency)
            || ! $this->occurredAt->startOfSecond()->equalTo($occurredAt->startOfSecond())
            || $this->networkClickId !== $clickId || $this->redemptionReference !== $redemptionReference) {
            throw new InvalidArgumentException('Managed conversion source evidence does not match the commercial event.');
        }
    }

    public function matchesNativeAttribution(NetworkLegSnapshot $leg): bool
    {
        $evidence = $leg->metadata['local_attribution_evidence'] ?? null;

        return $this->localOrderId !== null
            && $this->localOrderId === $leg->localOrderId
            && $leg->verifiedClickedAt !== null
            && is_array($evidence)
            && array_key_exists('engine_touch_at', $evidence)
            && $evidence['engine_touch_at'] === $this->engineTouchAt?->utc()->startOfSecond()->toIso8601String()
            && ($evidence['network_touch_at'] ?? null) === $leg->verifiedClickedAt->utc()->startOfSecond()->toIso8601String();
    }

    public function matchesRecorded(mixed $recorded): bool
    {
        if (! is_array($recorded)) {
            return false;
        }

        $expected = $this->toArray();
        ksort($expected);
        ksort($recorded);

        return $recorded === $expected;
    }

    /** @return array{provider: string, provider_event_id: string, engine_touch_at: string|null, invoice_allocation_hash?: string, engine_attribution_id?: string} */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'provider_event_id' => $this->providerEventId,
            'engine_touch_at' => $this->engineTouchAt?->toIso8601String(),
            ...($this->engineAttributionId === null ? [] : ['engine_attribution_id' => $this->engineAttributionId]),
            ...($this->invoiceAllocation === null ? [] : ['invoice_allocation_hash' => hash('sha256', json_encode($this->invoiceAllocation, JSON_THROW_ON_ERROR))]),
        ];
    }
}
