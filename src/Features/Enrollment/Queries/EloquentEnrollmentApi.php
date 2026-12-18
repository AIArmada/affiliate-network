<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Queries;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\DeleteOfferEnrollments;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\AgreementTerms;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\ApplicationSignalReader;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\RecentApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Carbon\CarbonImmutable;

final class EloquentEnrollmentApi implements ApplicationSignalReader, EnrollmentApi
{
    public function __construct(
        private readonly ApplicationStatusQuery $query,
        private readonly DeleteOfferEnrollments $deleteOfferEnrollments,
        private readonly CatalogApi $catalog,
        private readonly AffiliateIdentityResolver $identities,
    ) {}

    public function isApprovedForOffer(string $offerId, string $affiliateId): bool
    {
        return $this->query->isApprovedForOffer($offerId, $affiliateId);
    }

    public function isApprovedForOfferUnscoped(string $offerId, string $affiliateId): bool
    {
        return $this->query->isApprovedForOfferUnscoped($offerId, $affiliateId);
    }

    public function allowsPromotionUnscoped(OfferRecord $offer, string $affiliateId, ?int $connectionIdentity = null): bool
    {
        return $this->query->allowsPromotionUnscoped($offer, $affiliateId, $connectionIdentity);
    }

    public function hasAppliedForOffer(string $offerId, string $affiliateId): bool
    {
        return $this->query->hasAppliedForOffer($offerId, $affiliateId);
    }

    public function applicationStatusForOffer(string $offerId, string $affiliateId): ?ApplicationStatus
    {
        return $this->query->applicationStatusForOffer($offerId, $affiliateId);
    }

    public function applicationStatusMap(string $affiliateId, array $offerIds): array
    {
        return $this->query->applicationStatusMap($affiliateId, $offerIds);
    }

    public function creatorApplicationStatusMap(string $affiliateId, array $offerIds): array
    {
        return $this->query->creatorApplicationStatusMap($affiliateId, $offerIds);
    }

    public function approvedOfferIds(string $affiliateId, int $limit = 500): array
    {
        return $this->query->approvedOfferIds($affiliateId, $limit);
    }

    public function activeAgreementFor(string $offerId, string $affiliateId, ?CarbonImmutable $at = null): ?AgreementTerms
    {
        return $this->query->activeAgreementFor($offerId, $affiliateId, $at);
    }

    public function lockedAgreementForAcceptance(string $offerId, string $affiliateId, CarbonImmutable $at, int $connectionIdentity): ?AgreementTerms
    {
        return $this->query->lockedAgreementForAcceptance($offerId, $affiliateId, $at, $connectionIdentity);
    }

    public function deleteForOffer(string $offerId): void
    {
        $this->deleteOfferEnrollments->execute($offerId);
    }

    public function averageApprovalHoursForOffer(string $offerId, CarbonImmutable $since): ?float
    {
        return $this->query->averageApprovalHoursForOffer($offerId, $since);
    }

    /**
     * @param  list<string>  $offerIds
     * @return array<string, float|null>
     */
    public function averageApprovalHoursForOffers(array $offerIds, CarbonImmutable $since): array
    {
        return $this->query->averageApprovalHoursForOffers($offerIds, $since);
    }

    public function countPendingApplicationsUnscoped(): int
    {
        return AffiliateOfferApplication::withoutGlobalScope(ScopesByBelongsToOwner::class)->where('status', ApplicationStatus::Pending)->count();
    }

    public function recentPendingApplications(int $limit = 5): array
    {
        $applications = AffiliateOfferApplication::query()
            ->where('status', ApplicationStatus::Pending)
            ->latest('created_at')
            ->orderBy('id')
            ->limit(max(1, min(100, $limit)))
            ->get(['id', 'offer_id', 'affiliate_id', 'created_at']);

        $offers = $this->catalog->offerNamesUnscoped(array_values($applications->pluck('offer_id')->map(static fn ($id): string => (string) $id)->unique()->all()));
        $affiliates = $this->identities->accessibleCodes(array_values($applications->pluck('affiliate_id')->map(static fn ($id): string => (string) $id)->unique()->all()));
        $result = [];

        foreach ($applications as $application) {
            $offerId = (string) $application->offer_id;
            $affiliateId = (string) $application->affiliate_id;

            $result[] = new RecentApplication(
                (string) $application->getKey(),
                $offers[$offerId] ?? null,
                $affiliates[$affiliateId] ?? null,
                $application->created_at,
            );
        }

        return $result;
    }

    public function findSignalApplication(string $id): ?array
    {
        $application = AffiliateOfferApplication::query()->withoutGlobalScopes()->whereKey($id)->first();

        return $application === null ? null : [
            'offer_id' => $application->offer_id,
            'affiliate_id' => $application->affiliate_id,
            'status' => $application->status->value,
            'updated_at' => $application->updated_at->toIso8601String(),
            'approved_at' => $application->approved_at?->toIso8601String(),
        ];
    }
}
