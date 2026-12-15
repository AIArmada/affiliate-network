<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Data\NetworkAffiliate;
use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Data\MerchantAffiliate;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\CommerceSupport\Data\OwnerTableReference;
use Illuminate\Database\Eloquent\Relations\Relation;

final class AffiliatesIdentityDriver implements AffiliateIdentityResolver
{
    public function __construct(
        private readonly MerchantIdentity $merchants,
    ) {}

    public function ownerTable(): OwnerTableReference
    {
        return $this->merchants->ownerTable();
    }

    public function find(string $affiliateId): ?NetworkAffiliate
    {
        $merchant = $this->merchants->find($affiliateId);

        return $merchant === null ? null : $this->toNetworkAffiliate($merchant);
    }

    public function findAccessible(string $affiliateId): ?NetworkAffiliate
    {
        $merchant = $this->merchants->findAccessible($affiliateId);

        return $merchant === null ? null : $this->toNetworkAffiliate($merchant);
    }

    public function accessibleCodes(array $affiliateIds): array
    {
        return $this->merchants->accessibleCodes($affiliateIds);
    }

    public function lockForWrite(string $affiliateId, int $connectionIdentity): void
    {
        app(AffiliateAccessGuard::class)->lockForWrite($affiliateId, $connectionIdentity);
    }

    public function requiresMerchantProfile(): bool
    {
        return true;
    }

    public function hasMerchantProfile(string $affiliateId): bool
    {
        return $this->merchants->find($affiliateId) !== null;
    }

    private function toNetworkAffiliate(MerchantAffiliate $merchant): NetworkAffiliate
    {
        $userModel = config('auth.providers.users.model');
        $userId = null;

        if (is_string($merchant->ownerType)
            && $merchant->ownerId !== null
            && is_string($userModel)
            && $this->ownerResolvesToUserModel($merchant->ownerType, $userModel)) {
            $userId = (string) $merchant->ownerId;
        }

        return new NetworkAffiliate(
            id: $merchant->id,
            code: $merchant->code,
            handle: $merchant->handle,
            email: $merchant->email,
            ownerType: $merchant->ownerType,
            ownerId: $merchant->ownerId,
            userId: $userId,
        );
    }

    private function ownerResolvesToUserModel(string $ownerType, string $userModel): bool
    {
        $resolved = Relation::getMorphedModel($ownerType) ?? $ownerType;

        return is_a($resolved, $userModel, true);
    }
}
