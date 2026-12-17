<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use InvalidArgumentException;

final readonly class ExternalCommissionOutcome
{
    public string $siteId;

    public string $externalReference;

    public string $eventType;

    public string $currency;

    public string $evidenceReference;

    public function __construct(
        string $siteId,
        string $externalReference,
        string $eventType,
        public int $commissionMinor,
        string $currency,
        string $evidenceReference,
    ) {
        $this->siteId = mb_trim($siteId);
        $this->externalReference = mb_trim($externalReference);
        $this->eventType = mb_trim($eventType);
        $this->currency = mb_strtoupper(mb_trim($currency));
        $this->evidenceReference = mb_trim($evidenceReference);

        if ($commissionMinor < 0 || preg_match('/^[A-Z]{3}$/D', $this->currency) !== 1
            || $this->evidenceReference === '' || mb_strlen($this->evidenceReference) > 120
            || $this->siteId === '' || $this->externalReference === '' || $this->eventType === '') {
            throw new InvalidArgumentException('Invalid external commission outcome.');
        }
    }

    public function assertEvent(string $siteId, string $externalReference, string $eventType): void
    {
        if ($this->siteId !== $siteId || $this->externalReference !== $externalReference || $this->eventType !== $eventType) {
            throw new InvalidArgumentException('External commission outcome does not match the commercial event.');
        }
    }

    /** @return array{site_id: string, external_reference: string, event_type: string, commission_minor: int, currency: string, evidence_reference: string} */
    public function toArray(): array
    {
        return [
            'site_id' => $this->siteId,
            'external_reference' => $this->externalReference,
            'event_type' => $this->eventType,
            'commission_minor' => $this->commissionMinor,
            'currency' => $this->currency,
            'evidence_reference' => $this->evidenceReference,
        ];
    }

    public static function matchesRecorded(mixed $recorded, ?self $outcome): bool
    {
        if ($outcome === null || ! is_array($recorded)) {
            return $recorded === null && $outcome === null;
        }

        $expected = $outcome->toArray();
        ksort($recorded);
        ksort($expected);

        return $recorded === $expected;
    }

    /** @param  array<string, mixed>  $value */
    public static function fromArray(array $value): self
    {
        if (! is_string($value['site_id'] ?? null) || ! is_string($value['external_reference'] ?? null)
            || ! is_string($value['event_type'] ?? null) || ! is_string($value['currency'] ?? null)
            || ! is_string($value['evidence_reference'] ?? null)) {
            throw new InvalidArgumentException('Invalid external commission evidence.');
        }

        if (! is_int($value['commission_minor'] ?? null)) {
            throw new InvalidArgumentException('Invalid external commission amount.');
        }

        return new self(
            $value['site_id'],
            $value['external_reference'],
            $value['event_type'],
            $value['commission_minor'],
            $value['currency'],
            $value['evidence_reference'],
        );
    }
}
