<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use Carbon\CarbonImmutable;

interface ManagedProgramCommission
{
    public function assertProgram(string $programId, ?string $ownerType, string | int | null $ownerId, int $connectionIdentity): void;

    public function assertEligible(string $programId, ?string $ownerType, string | int | null $ownerId, string $affiliateId, ?string $currency, CarbonImmutable $occurredAt, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference): ?string;

    /** @return array{commission: int, schedule: array<string, mixed>, grantId: string|null} */
    public function resolve(string $programId, ?string $ownerType, string | int | null $ownerId, ?string $subjectType, ?string $subjectKey, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference): array;

    /** @param array<string, mixed> $schedule */
    public function reprice(array $schedule, int $revenueMinor): int;
}
