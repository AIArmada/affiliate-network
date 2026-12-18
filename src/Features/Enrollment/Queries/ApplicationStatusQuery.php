<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Queries;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\AgreementTerms;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final class ApplicationStatusQuery
{
    public function __construct(private readonly AffiliateIdentityResolver $identities) {}

    public function isApprovedForOffer(string $offerId, string $affiliateId): bool
    {
        return AffiliateOfferApplication::query()
            ->where('offer_id', $offerId)
            ->where('affiliate_id', $affiliateId)
            ->where('status', ApplicationStatus::Approved)
            ->exists();
    }

    public function isApprovedForOfferUnscoped(string $offerId, string $affiliateId): bool
    {
        return AffiliateOfferApplication::query()
            ->withoutGlobalScopes()
            ->where('offer_id', $offerId)
            ->where('affiliate_id', $affiliateId)
            ->where('status', ApplicationStatus::Approved)
            ->exists();
    }

    public function allowsPromotionUnscoped(OfferRecord $offer, string $affiliateId, ?int $connectionIdentity = null): bool
    {
        $query = AffiliateOfferApplication::query()
            ->withoutGlobalScopes()
            ->where('offer_id', $offer->id)
            ->where('affiliate_id', $affiliateId);

        if ($connectionIdentity !== null) {
            $connection = $query->getModel()->getConnection();

            if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
                throw new LogicException('Promotion permission requires a shared active transaction.');
            }

            $query->sharedLock();
        }

        $application = $query->first(['status']);

        return $application === null
            ? ! $offer->requiresApproval && $offer->visibility === OfferVisibility::Public
            : $application->isApproved();
    }

    public function hasAppliedForOffer(string $offerId, string $affiliateId): bool
    {
        return AffiliateOfferApplication::query()
            ->where('offer_id', $offerId)
            ->where('affiliate_id', $affiliateId)
            ->exists();
    }

    public function applicationStatusForOffer(string $offerId, string $affiliateId): ?ApplicationStatus
    {
        $status = AffiliateOfferApplication::query()
            ->where('offer_id', $offerId)
            ->where('affiliate_id', $affiliateId)
            ->value('status');

        return $this->normalizeStatus($status);
    }

    /**
     * @param  array<int, string>  $offerIds
     * @return array<string, ApplicationStatus|null>
     */
    public function applicationStatusMap(string $affiliateId, array $offerIds): array
    {
        return $this->statusMap(AffiliateOfferApplication::query(), $affiliateId, $offerIds);
    }

    /**
     * @param  array<int, string>  $offerIds
     * @return array<string, ApplicationStatus|null>
     */
    public function creatorApplicationStatusMap(string $affiliateId, array $offerIds): array
    {
        $config = OwnerScopeConfigFactory::fromConfig('affiliate-network.owner');
        $owner = OwnerContext::resolveConfigured($config);

        if ($config->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        $identity = $this->identities->findAccessible($affiliateId);

        if ($identity === null || ($config->enabled && (
            $identity->ownerType !== $owner?->getMorphClass()
            || (string) $identity->ownerId !== (string) $owner?->getKey()
        ))) {
            throw new AuthorizationException('The affiliate does not belong to the current creator.');
        }

        return $this->statusMap(AffiliateOfferApplication::query()->withoutOwnerScope(), $affiliateId, $offerIds);
    }

    /**
     * @param  Builder<AffiliateOfferApplication>  $query
     * @param  array<int, string>  $offerIds
     * @return array<string, ApplicationStatus|null>
     */
    private function statusMap(Builder $query, string $affiliateId, array $offerIds): array
    {
        $map = [];

        foreach ($offerIds as $offerId) {
            $map[(string) $offerId] = null;
        }

        if ($map === []) {
            return $map;
        }

        foreach ($query
            ->where('affiliate_id', $affiliateId)
            ->whereIn('offer_id', array_keys($map))
            ->pluck('status', 'offer_id') as $offerId => $status) {
            $map[(string) $offerId] = $this->normalizeStatus($status);
        }

        return $map;
    }

    /**
     * @return array<int, string>
     */
    public function approvedOfferIds(string $affiliateId, int $limit = 500): array
    {
        $limit = max(1, $limit);

        return AffiliateOfferApplication::query()
            ->where('affiliate_id', $affiliateId)
            ->where('status', ApplicationStatus::Approved)
            ->limit($limit)
            ->pluck('offer_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function activeAgreementFor(string $offerId, string $affiliateId, ?CarbonImmutable $at = null): ?AgreementTerms
    {
        return $this->resolveAgreement(AffiliateOfferAgreement::query(), $offerId, $affiliateId, $at ?? CarbonImmutable::now());
    }

    public function lockedAgreementForAcceptance(string $offerId, string $affiliateId, CarbonImmutable $at, int $connectionIdentity): ?AgreementTerms
    {
        $query = AffiliateOfferAgreement::query()->withoutOwnerScope();
        $connection = $query->getModel()->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Commercial agreement resolution requires a shared active transaction.');
        }

        return $this->resolveAgreement($query->sharedLock(), $offerId, $affiliateId, $at);
    }

    /** @param Builder<AffiliateOfferAgreement> $query */
    private function resolveAgreement(Builder $query, string $offerId, string $affiliateId, CarbonImmutable $at): ?AgreementTerms
    {
        $agreements = $query
            ->where('offer_id', $offerId)
            ->where('affiliate_id', $affiliateId)
            ->whereNotIn('status', [AgreementStatus::Proposed->value, AgreementStatus::Rejected->value])
            ->orderByDesc('version')
            ->get();

        foreach ($agreements as $agreement) {
            $start = $agreement->effectiveStart();

            if ($start === null || $start->gt($at)) {
                continue;
            }

            if ($agreement->wasCancelledBeforeStart()) {
                continue;
            }

            return $agreement->isEffectiveAt($at) ? $agreement->toTerms() : null;
        }

        return null;
    }

    public function averageApprovalHoursForOffer(string $offerId, CarbonImmutable $since): ?float
    {
        return $this->averageApprovalHoursForOffers([$offerId], $since)[$offerId] ?? null;
    }

    /**
     * @param  list<string>  $offerIds
     * @return array<string, float|null>
     */
    public function averageApprovalHoursForOffers(array $offerIds, CarbonImmutable $since): array
    {
        $totals = [];
        $counts = [];

        foreach ($offerIds as $offerId) {
            $totals[$offerId] = 0.0;
            $counts[$offerId] = 0;
        }

        if ($offerIds === []) {
            return [];
        }

        $applications = AffiliateOfferApplication::query()
            ->withoutGlobalScopes()
            ->whereIn('offer_id', $offerIds)
            ->where('status', ApplicationStatus::Approved)
            ->whereNotNull('approved_at')
            ->where('approved_at', '>=', $since)
            ->select(['id', 'offer_id', 'created_at', 'approved_at'])
            ->lazyById(500);

        foreach ($applications as $application) {
            if ($application->approved_at === null) {
                continue;
            }

            $offerId = (string) $application->offer_id;
            $totals[$offerId] = ($totals[$offerId] ?? 0.0) + $application->created_at->diffInMinutes($application->approved_at) / 60;
            $counts[$offerId] = ($counts[$offerId] ?? 0) + 1;
        }

        $averages = [];

        foreach ($offerIds as $offerId) {
            $averages[$offerId] = $counts[$offerId] > 0 ? $totals[$offerId] / $counts[$offerId] : null;
        }

        return $averages;
    }

    private function normalizeStatus(mixed $status): ?ApplicationStatus
    {
        if ($status instanceof ApplicationStatus) {
            return $status;
        }

        return is_string($status) ? ApplicationStatus::tryFrom($status) : null;
    }
}
