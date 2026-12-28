<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use Carbon\CarbonImmutable;

interface ManagedProgramCommission
{
    public function assertProgram(string $programId, ?string $ownerType, string | int | null $ownerId, int $connectionIdentity): void;

    public function assertEligible(string $programId, ?string $ownerType, string | int | null $ownerId, string $affiliateId, ?string $currency, CarbonImmutable $occurredAt, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference, bool $lock = true): ?string;

    /**
     * @param  array{lines: list<array<string, mixed>>, order_discount_minor: int, order_shipping_minor: int, subtotal_minor: int, customer_type: string|null, customer_id: string|null, order_owner_type: string|null, order_owner_id: string|null, renewal_of: string|null, subscription_reference: string|null, conversion_type: string, source_event_id: string|null, external_reference: string|null}|null  $pricingFacts
     * @return array{commission: int, schedule: array<string, mixed>, grantId: string|null, pricingContext: array<string, mixed>}
     */
    public function resolve(string $programId, ?string $ownerType, string | int | null $ownerId, ?string $subjectType, ?string $subjectKey, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference, ?array $pricingFacts = null): array;

    /** @param array<string, mixed> $schedule */
    public function reprice(array $schedule, int $revenueMinor): int;
}
