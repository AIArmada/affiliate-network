<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\NetworkAffiliate;
use AIArmada\CommerceSupport\Data\OwnerTableReference;

/**
 * Resolve affiliate identity for the network.
 *
 * The network identifies affiliates by opaque id; only the adapter knows
 * what an affiliate is. find() is an explicit global lookup (no scope
 * enforcement) for entering owner contexts; findAccessible() additionally
 * requires the affiliate to be visible in the current owner scope.
 */
interface AffiliateIdentityResolver
{
    public function ownerTable(): ?OwnerTableReference;

    public function find(string $affiliateId): ?NetworkAffiliate;

    public function findAccessible(string $affiliateId): ?NetworkAffiliate;

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, string>
     */
    public function accessibleCodes(array $affiliateIds): array;

    public function lockForWrite(string $affiliateId, int $connectionIdentity): void;

    /**
     * Whether this resolver distinguishes merchant profiles from host users.
     */
    public function requiresMerchantProfile(): bool;

    /**
     * Whether the id resolves to a merchant profile in this adapter.
     */
    public function hasMerchantProfile(string $affiliateId): bool;
}
