<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class VerifiedExternalServiceEvidence
{
    public function __construct(
        public ExternalServiceSubject $subject,
        public string $provider,
        public string $providerEventId,
        public string $approvalReference,
        public CarbonImmutable $occurredAt,
    ) {}

    public function key(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->providerEventId], JSON_THROW_ON_ERROR));
    }

    public function matches(ExternalServiceSubject $subject): bool
    {
        foreach ([$this->provider, $this->providerEventId, $this->approvalReference] as $value) {
            if ($value === '' || $value !== mb_trim($value) || mb_strlen($value) > 191 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                return false;
            }
        }

        return hash_equals($subject->fingerprint(), $this->subject->fingerprint())
            && ! $this->occurredAt->isFuture()
            && ! $this->occurredAt->lt($subject->originalOccurredAt)
            && ($subject->operation !== 'post' || $this->occurredAt->startOfSecond()->equalTo($subject->originalOccurredAt));
    }

    /** @return array<string, string> */
    public function audit(): array
    {
        return [
            'identity' => $this->key(),
            'terms' => $this->subject->fingerprint(),
            'approval' => hash('sha256', $this->approvalReference),
            'occurred_at' => $this->occurredAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
