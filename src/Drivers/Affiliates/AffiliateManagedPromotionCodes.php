<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedRedemption;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionCodeAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionRedemptionVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedPromotionRedemption;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

final readonly class AffiliateManagedPromotionCodes implements ManagedPromotionCodes
{
    public function __construct(
        private PromotionCodeAdministration $codes,
        private AffiliateAccessGuard $access,
        private AffiliateIdentityResolver $identities,
    ) {}

    public function issue(string $affiliateId, string $programId, string $siteId, string $code, ?CarbonImmutable $startsAt, ?CarbonImmutable $endsAt, int $connectionIdentity, ?string $grantId): string
    {
        $this->access->assertConnection($connectionIdentity);

        return $this->codes->issue($affiliateId, $programId, $siteId, $code, $startsAt, $endsAt, $grantId);
    }

    /** @return array{id: string, code: string} */
    public function issuePass(string $affiliateId, string $programId, string $siteId, CarbonImmutable $expiresAt, int $connectionIdentity, ?string $grantId): array
    {
        $this->access->assertConnection($connectionIdentity);
        $pass = $this->codes->issuePass($affiliateId, $programId, $siteId, $expiresAt, $grantId);

        return ['id' => $pass->id, 'code' => $pass->token];
    }

    public function claimRedemption(VerifiedManagedRedemption $redemption, int $connectionIdentity, ?string $grantId): void
    {
        $this->access->assertConnection($connectionIdentity);
        $this->codes->claimVerifiedRedemption(new VerifiedPromotionRedemption(
            $redemption->provider,
            $redemption->providerRedemptionId,
            $redemption->evidenceReference,
            $redemption->promotionCodeId,
            $redemption->siteId,
            $redemption->programId,
            $redemption->affiliateId,
            $redemption->externalReference,
            $redemption->eventType,
            $redemption->revenueMinor,
            $redemption->currency,
            $redemption->occurredAt,
            $redemption->redeemedAt,
        ), $connectionIdentity, $grantId);
    }

    public function revoke(string $id, string $affiliateId, string $programId, string $siteId, int $connectionIdentity): void
    {
        $this->access->assertConnection($connectionIdentity);
        $identity = $this->identities->find($affiliateId) ?? throw new ModelNotFoundException('Promotion affiliate not found.');
        $owner = OwnerContext::fromTypeAndIdOrFail($identity->ownerType, $identity->ownerId);

        OwnerContext::withOwner($owner, fn () => $this->codes->revoke($id, $affiliateId, $programId, $siteId));
    }

    public function verifyRedemption(string $siteId, string $evidenceReference): ?VerifiedManagedRedemption
    {
        if (! app()->bound(PromotionRedemptionVerifier::class)) {
            return null;
        }

        $verified = app(PromotionRedemptionVerifier::class)->verify($siteId, $evidenceReference);

        if ($verified === null || $verified->scopeReference !== $siteId || $verified->evidenceReference !== $evidenceReference) {
            return null;
        }

        return new VerifiedManagedRedemption(
            $verified->provider,
            $verified->providerRedemptionId,
            $verified->evidenceReference,
            $verified->promotionCodeId,
            $verified->scopeReference,
            $verified->programId,
            $verified->affiliateId,
            $verified->externalReference,
            $verified->eventType,
            $verified->revenueMinor,
            $verified->currency,
            $verified->occurredAt,
            $verified->redeemedAt,
        );
    }

    public function isActive(string $id, string $affiliateId, string $programId, string $siteId, string $code, CarbonImmutable $at, ?string $grantId): bool
    {
        $identity = $this->identities->find($affiliateId);

        if ($identity === null) {
            return false;
        }

        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($identity->ownerType, $identity->ownerId);

            return OwnerContext::withOwner($owner, fn (): bool => $this->codes->isActive($id, $affiliateId, $programId, $siteId, $code, $at, $grantId));
        } catch (AuthorizationException | InvalidArgumentException | ModelNotFoundException) {
            return false;
        }
    }
}
