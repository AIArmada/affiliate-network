<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Queries;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionLinks;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

final readonly class ManagedPromotionEligibility
{
    public function __construct(private CatalogApi $catalog, private SitesApi $sites, private AffiliateIdentityResolver $identities, private EnrollmentApi $enrollments) {}

    public function allows(string $offerId, string $affiliateId, ?string $trackingLinkId = null, ?string $publicLinkId = null): bool
    {
        if ($trackingLinkId === null && $publicLinkId === null) {
            return $this->withEligible($offerId, $affiliateId, null);
        }

        return $this->withEligible($offerId, $affiliateId, fn (OfferRecord $offer, ?string $grantId): bool => $trackingLinkId !== null && $publicLinkId !== null
            && $offer->managedProgramId !== null && app()->bound(ManagedPromotionLinks::class)
            && app(ManagedPromotionLinks::class)->isActive($trackingLinkId, $affiliateId, $publicLinkId, $offer->managedProgramId, $grantId));
    }

    public function allowsCoupon(string $offerId, string $affiliateId, string $codeId, string $siteId, string $code, CarbonImmutable $at): bool
    {
        return $this->withEligible($offerId, $affiliateId, fn (OfferRecord $offer, ?string $grantId): bool => $offer->siteId === $siteId && $offer->managedProgramId !== null
            && app()->bound(ManagedPromotionCodes::class)
            && app(ManagedPromotionCodes::class)->isActive($codeId, $affiliateId, $offer->managedProgramId, $siteId, $code, $at, $grantId));
    }

    /** @param (Closure(OfferRecord, ?string): bool)|null $check */
    private function withEligible(string $offerId, string $affiliateId, ?Closure $check): bool
    {
        $offer = $this->catalog->findOfferUnscoped($offerId);

        if ($offer === null) {
            return false;
        }

        if ($offer->managedProgramId === null) {
            return $check === null;
        }

        $identity = $this->identities->find($affiliateId);
        if ($identity === null || ! app()->bound(ManagedProgramCommission::class)) {
            return false;
        }

        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($identity->ownerType, $identity->ownerId);
            $connection = (new AffiliateOfferLink)->getConnection();

            return OwnerContext::withOwner($owner, fn (): bool => $connection->transaction(function () use ($offer, $affiliateId, $connection, $check): bool {
                $this->identities->lockForWrite($affiliateId, spl_object_id($connection));
                $lockedOffer = $this->catalog->lockOfferUnscoped($offer->id, spl_object_id($connection));
                $site = $this->sites->lockSiteUnscoped($offer->siteId, spl_object_id($connection));
                if ($site === null || ! $site->isVerified() || $lockedOffer === null
                    || $lockedOffer->siteId !== $site->id || $lockedOffer->managedProgramId !== $offer->managedProgramId
                    || $lockedOffer->payoutOperator !== $offer->payoutOperator || ! $lockedOffer->isActiveAt(CarbonImmutable::now())) {
                    return false;
                }

                if (! $this->enrollments->allowsPromotionUnscoped($lockedOffer, $affiliateId, spl_object_id($connection))) {
                    return false;
                }

                $grantId = app(ManagedProgramCommission::class)->assertEligible(
                    $offer->managedProgramId ?? throw new InvalidArgumentException('Managed program required.'),
                    $site->ownerType,
                    $site->ownerId,
                    $affiliateId,
                    $lockedOffer->currency,
                    CarbonImmutable::now(),
                    spl_object_id($connection),
                    $lockedOffer->siteId,
                    $lockedOffer->id,
                    $lockedOffer->payoutOperator->value,
                );

                return $check === null || $check($lockedOffer, $grantId);
            }));
        } catch (AuthorizationException | InvalidArgumentException | ModelNotFoundException) {
            return false;
        }
    }
}
