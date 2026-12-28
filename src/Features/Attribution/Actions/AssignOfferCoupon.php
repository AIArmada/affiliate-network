<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\AffiliateProfileGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

final class AssignOfferCoupon
{
    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
        private readonly EnrollmentApi $enrollments,
        private readonly AffiliateProfileGuard $affiliateProfileGuard,
        private readonly AffiliateIdentityResolver $identities,
    ) {}

    /** @param array<string, mixed>|null $metadata */
    public function execute(
        string $offerId,
        string $affiliateId,
        string $code,
        ?CarbonImmutable $startsAt = null,
        ?CarbonImmutable $endsAt = null,
        ?array $metadata = null,
    ): AffiliateOfferCoupon {
        $normalized = mb_strtoupper(mb_trim($code));

        if (preg_match('/^[A-Z0-9_-]{1,64}$/', $normalized) !== 1) {
            throw new RuntimeException('Coupon codes must be alphanumeric with hyphens or underscores, at most 64 characters.');
        }

        return $this->assign($offerId, $affiliateId, $normalized, $startsAt, $endsAt, $metadata, false);
    }

    /** @param array<string, mixed>|null $metadata */
    public function issuePass(string $offerId, string $affiliateId, CarbonImmutable $expiresAt, ?array $metadata = null): AffiliateOfferCoupon
    {
        return $this->assign($offerId, $affiliateId, '', CarbonImmutable::now()->startOfSecond(), $expiresAt->startOfSecond(), $metadata, true);
    }

    /** @param array<string, mixed>|null $metadata */
    private function assign(string $offerId, string $affiliateId, string $normalized, ?CarbonImmutable $startsAt, ?CarbonImmutable $endsAt, ?array $metadata, bool $singleUse): AffiliateOfferCoupon
    {
        $this->affiliateProfileGuard->assertCanWriteFor($affiliateId);

        $offer = $this->catalog->findOfferUnscoped($offerId);

        if (! $offer instanceof OfferRecord || ! $offer->isActiveAt(CarbonImmutable::now())) {
            throw new RuntimeException('Coupons can only be assigned to active offers.');
        }

        if (! $this->sites->isVerified($offer->siteId)) {
            throw new RuntimeException('Coupons can only be assigned for verified sites.');
        }

        if (! $this->enrollments->allowsPromotionUnscoped($offer, $affiliateId)) {
            throw new RuntimeException('Affiliate is not approved for this offer.');
        }

        $site = $this->sites->findByIdUnscoped($offer->siteId);
        $scope = OwnerScopeConfigFactory::fromConfig('affiliate-network.owner');
        $caller = OwnerContext::resolveConfigured($scope);

        if ($scope->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($caller);
        }

        $identity = $this->identities->find($affiliateId);
        $siteOwnerMatches = $scope->enabled && $caller !== null && $site !== null
            && $site->ownerType === $caller->getMorphClass()
            && (string) $site->ownerId === (string) $caller->getKey();
        $actorMatchesAffiliate = auth()->id() !== null && $identity !== null
            && ((string) $identity->userId === (string) auth()->id() || $identity->id === (string) auth()->id());
        $affiliateAccessible = $this->identities->findAccessible($affiliateId) !== null;
        $privilegedSystem = $scope->enabled && OwnerContext::isExplicitGlobal();

        if ($scope->enabled && ! $siteOwnerMatches && ! $actorMatchesAffiliate && ! $affiliateAccessible && ! $privilegedSystem) {
            throw new AuthorizationException('You are not authorized to assign coupons for this offer.');
        }

        $merchantAssignment = $scope->enabled && ! $singleUse && $caller !== null && $site !== null
            && $site->ownerType === $caller->getMorphClass()
            && (string) $site->ownerId === (string) $caller->getKey();

        $connection = (new AffiliateOfferCoupon)->getConnection();

        $issue = fn (): AffiliateOfferCoupon => $connection->transaction(function () use ($offer, $affiliateId, $normalized, $startsAt, $endsAt, $metadata, $singleUse, $connection, $merchantAssignment, $site): AffiliateOfferCoupon {
            $this->affiliateProfileGuard->lockForWrite($affiliateId, spl_object_id($connection));

            $lockedOffer = $this->catalog->lockOfferUnscoped($offer->id, spl_object_id($connection));
            $lockedSite = $this->sites->lockSiteUnscoped($offer->siteId, spl_object_id($connection));

            if ($lockedOffer === null || $lockedSite === null || ! $lockedSite->isVerified()
                || $lockedOffer->siteId !== $lockedSite->id || $lockedOffer->managedProgramId !== $offer->managedProgramId
                || ($merchantAssignment && ($lockedSite->ownerType !== $site->ownerType || (string) $lockedSite->ownerId !== (string) $site->ownerId))
                || ! $lockedOffer->isActiveAt(CarbonImmutable::now())) {
                throw new RuntimeException('Promotion offer or site changed during issuance.');
            }

            if (! $this->enrollments->allowsPromotionUnscoped($lockedOffer, $affiliateId, spl_object_id($connection))) {
                throw new RuntimeException('Affiliate is not approved for this offer.');
            }

            $offer = $lockedOffer;
            $canonicalPromotionCodeId = null;
            $canonicalProgramId = null;

            if ($singleUse && $offer->managedProgramId === null) {
                throw new RuntimeException('Pass issuance requires a canonical managed program.');
            }

            if ($offer->managedProgramId !== null) {
                if (! app()->bound(ManagedProgramCommission::class) || ! app()->bound(ManagedPromotionCodes::class)) {
                    throw AffiliatesNotInstalled::forFeature('managed promotion');
                }

                $grantId = app(ManagedProgramCommission::class)->assertEligible($offer->managedProgramId, $lockedSite->ownerType, $lockedSite->ownerId, $affiliateId, $offer->currency, CarbonImmutable::now(), spl_object_id($connection), $offer->siteId, $offer->id, $offer->payoutOperator->value);
                $canonicalProgramId = $offer->managedProgramId;
                $codes = app(ManagedPromotionCodes::class);

                if ($singleUse) {
                    $pass = $codes->issuePass($affiliateId, $canonicalProgramId, $offer->siteId, $endsAt ?? throw new RuntimeException('Pass expiration is required.'), spl_object_id($connection), $grantId);
                    $canonicalPromotionCodeId = $pass['id'];
                    $normalized = $pass['code'];
                } else {
                    $canonicalPromotionCodeId = $codes->issue($affiliateId, $canonicalProgramId, $offer->siteId, $normalized, $startsAt, $endsAt, spl_object_id($connection), $grantId);
                }
            }

            $exists = AffiliateOfferCoupon::query()
                ->withoutGlobalScopes()
                ->where('site_id', $offer->siteId)
                ->where('code', $normalized)
                ->exists();

            if ($exists) {
                throw new RuntimeException('Coupon code is already assigned for this site.');
            }

            $merchant = OwnerContext::fromTypeAndIdOrFail($lockedSite->ownerType, $lockedSite->ownerId);
            $coupon = OwnerContext::withOwner($merchant, fn (): AffiliateOfferCoupon => AffiliateOfferCoupon::create([
                'offer_id' => $offer->id,
                'site_id' => $offer->siteId,
                'affiliate_id' => $affiliateId,
                'code' => $normalized,
                'canonical_promotion_code_id' => $canonicalPromotionCodeId,
                'canonical_program_id' => $canonicalProgramId,
                'is_active' => true,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'metadata' => $metadata,
            ]));

            if (! $coupon->exists) {
                throw new RuntimeException('Offer coupon persistence was cancelled.');
            }

            return $coupon;
        });

        if (! $merchantAssignment) {
            return $issue();
        }

        if ($identity === null) {
            throw new RuntimeException('Affiliate identity is unavailable.');
        }

        $creator = OwnerContext::fromTypeAndIdOrFail($identity->ownerType, $identity->ownerId);

        return OwnerContext::withOwner($creator, $issue);
    }
}
