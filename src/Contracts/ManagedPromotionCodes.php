<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\VerifiedManagedRedemption;
use Carbon\CarbonImmutable;

interface ManagedPromotionCodes
{
    public function issue(string $affiliateId, string $programId, string $siteId, string $code, ?CarbonImmutable $startsAt, ?CarbonImmutable $endsAt, int $connectionIdentity, ?string $grantId): string;

    /** @return array{id: string, code: string} */
    public function issuePass(string $affiliateId, string $programId, string $siteId, CarbonImmutable $expiresAt, int $connectionIdentity, ?string $grantId): array;

    public function claimRedemption(VerifiedManagedRedemption $redemption, int $connectionIdentity, ?string $grantId): void;

    public function revoke(string $id, string $affiliateId, string $programId, string $siteId, int $connectionIdentity): void;

    public function verifyRedemption(string $siteId, string $evidenceReference): ?VerifiedManagedRedemption;

    public function isActive(string $id, string $affiliateId, string $programId, string $siteId, string $code, CarbonImmutable $at, ?string $grantId): bool;
}
