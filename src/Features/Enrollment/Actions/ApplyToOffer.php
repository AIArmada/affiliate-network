<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramEnrollment;
use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Events\ApplicationApproved;
use AIArmada\AffiliateNetwork\Events\ApplicationSubmitted;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Exceptions\ApplicationAlreadySubmittedException;
use AIArmada\AffiliateNetwork\Exceptions\RestrictionViolatedException;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\AffiliateProfileGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use RuntimeException;

final class ApplyToOffer
{
    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
        private readonly AffiliateIdentityResolver $identities,
        private readonly AffiliateProfileGuard $affiliateProfileGuard,
    ) {}

    public function execute(
        string $offerId,
        string $affiliateId,
        ?string $reason = null,
        ?string $invitationToken = null,
        ?RestrictionContext $restrictionContext = null,
    ): AffiliateOfferApplication {
        $this->affiliateProfileGuard->assertCanWriteFor($affiliateId);

        $affiliate = $this->identities->findAccessible($affiliateId);

        if ($affiliate === null) {
            throw new ModelNotFoundException(sprintf('Affiliate [%s] not found.', $affiliateId));
        }

        $offer = $this->catalog->findOfferUnscoped($offerId);

        if (! $offer instanceof OfferRecord) {
            $offerModelClass = config('affiliate-network.models.offer');

            if (is_string($offerModelClass) && is_a($offerModelClass, Model::class, true)) {
                throw (new ModelNotFoundException)->setModel($offerModelClass, [$offerId]);
            }

            throw new ModelNotFoundException(sprintf('Affiliate offer [%s] not found.', $offerId));
        }

        if ($offer->status !== OfferStatus::Published) {
            throw new RuntimeException('Only published offers accept applications.');
        }

        $site = $this->sites->findByIdUnscoped($offer->siteId);

        if (! $site instanceof SiteRecord || ! $this->sites->isVerified($offer->siteId)) {
            throw new RuntimeException('Applications are only accepted for verified sites.');
        }

        if ($restrictionContext !== null) {
            $violation = $this->catalog->evaluateRestrictions($offer, $restrictionContext);

            if ($violation !== null) {
                throw RestrictionViolatedException::forOffer($offerId, $violation);
            }
        }

        $owner = OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);
        $affiliateOwner = OwnerContext::fromTypeAndId($affiliate->ownerType, $affiliate->ownerId);
        $connection = (new AffiliateOfferApplication)->getConnection();

        if ((new AffiliateOfferInvitation)->getConnection() !== $connection) {
            throw new RuntimeException('Offer enrollment requires a shared database connection.');
        }

        return $connection->transaction(function () use ($offer, $site, $affiliateId, $reason, $invitationToken, $restrictionContext, $connection, $owner, $affiliateOwner): AffiliateOfferApplication {
            OwnerContext::withOwner($affiliateOwner, fn () => $this->affiliateProfileGuard->lockForWrite($affiliateId, spl_object_id($connection)));

            return OwnerContext::withOwner($owner, function () use ($offer, $site, $affiliateId, $reason, $invitationToken, $restrictionContext, $connection, $affiliateOwner): AffiliateOfferApplication {
                [$offer, $site] = $this->lockEnrollmentScope($offer, $site, spl_object_id($connection));

                if ($restrictionContext !== null) {
                    $violation = $this->catalog->evaluateRestrictions($offer, $restrictionContext);

                    if ($violation !== null) {
                        throw RestrictionViolatedException::forOffer($offer->id, $violation);
                    }
                }

                $explicitInvitation = $invitationToken !== null && $invitationToken !== '';
                $invitation = $explicitInvitation ? $this->activeInvitation($offer, $affiliateId, $invitationToken) : null;

                if ($explicitInvitation && $invitation === null) {
                    throw new RuntimeException('Invitation is no longer valid.');
                }

                $existing = AffiliateOfferApplication::query()
                    ->where('offer_id', $offer->id)
                    ->where('affiliate_id', $affiliateId)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if ($existing->status === ApplicationStatus::Revoked) {
                        throw ApplicationAlreadySubmittedException::forOffer($offer->id);
                    }

                    if ($existing->status !== ApplicationStatus::Rejected) {
                        if ($explicitInvitation) {
                            throw ApplicationAlreadySubmittedException::forOffer($offer->id);
                        }

                        return $existing;
                    }

                    $cooldownDays = (int) config('affiliate-network.applications.cooldown_days', 7);
                    $base = $existing->rejected_at ?? $existing->updated_at;

                    if (! CarbonImmutable::parse($base)->addDays($cooldownDays)->isPast()) {
                        throw ApplicationAlreadySubmittedException::forOffer($offer->id);
                    }
                }

                $invitation ??= $this->activeInvitation($offer, $affiliateId, null);

                if ($offer->visibility !== OfferVisibility::Public && $invitation === null) {
                    throw new RuntimeException('This offer is invite-only.');
                }

                if ($existing !== null) {
                    $this->joinManagedProgram($offer, $site, $affiliateId, $affiliateOwner, spl_object_id($connection));

                    if (! $existing->update([
                        'status' => ApplicationStatus::Pending,
                        'invitation_id' => $invitation?->getKey(),
                        'reason' => $reason,
                        'rejection_reason' => null,
                        'reviewed_by' => null,
                        'reviewed_at' => null,
                        'approved_at' => null,
                        'rejected_at' => null,
                    ])) {
                        throw new RuntimeException('Offer reapplication was cancelled.');
                    }

                    $this->consumeInvitation($invitation);
                    $application = $existing->fresh() ?? $existing;
                    event(new ApplicationSubmitted(...$this->eventPayload($application, $offer, $site)));

                    return $application;
                }

                $autoApprove = ! $offer->requiresApproval
                    || (bool) config('affiliate-network.applications.auto_approve', false)
                    || ($invitation?->auto_approve === true);

                $status = $autoApprove ? ApplicationStatus::Approved : ApplicationStatus::Pending;

                try {
                    return $connection->transaction(function () use ($offer, $site, $affiliateId, $reason, $invitation, $status, $connection, $affiliateOwner): AffiliateOfferApplication {
                        $this->joinManagedProgram($offer, $site, $affiliateId, $affiliateOwner, spl_object_id($connection));

                        $application = AffiliateOfferApplication::query()->create([
                            'offer_id' => $offer->id,
                            'affiliate_id' => $affiliateId,
                            'invitation_id' => $invitation?->getKey(),
                            'status' => $status,
                            'reason' => $reason,
                            'reviewed_at' => $status === ApplicationStatus::Approved ? CarbonImmutable::now() : null,
                            'approved_at' => $status === ApplicationStatus::Approved ? CarbonImmutable::now() : null,
                        ]);

                        if (! $application->exists) {
                            throw new RuntimeException('Offer application was cancelled.');
                        }

                        $this->consumeInvitation($invitation);
                        event(new ApplicationSubmitted(...$this->eventPayload($application, $offer, $site)));

                        if ($status === ApplicationStatus::Approved) {
                            $connection->afterCommit(fn () => event(new ApplicationApproved(
                                ...$this->eventPayload($application, $offer, $site, approved: true),
                            )));
                        }

                        return $application;
                    });
                } catch (QueryException $exception) {
                    if (! self::isUniqueConstraintViolation($exception)) {
                        throw $exception;
                    }

                    $raced = AffiliateOfferApplication::query()
                        ->where('offer_id', $offer->id)
                        ->where('affiliate_id', $affiliateId)
                        ->lockForUpdate()
                        ->first();

                    if ($raced === null) {
                        throw $exception;
                    }

                    if ($explicitInvitation || (! $raced->isPending() && ! $raced->isApproved())) {
                        throw ApplicationAlreadySubmittedException::forOffer($offer->id);
                    }

                    return $raced;
                }
            });
        }, attempts: 3);
    }

    /**
     * @return array{applicationId: string, offerId: string, offerName: string, siteId: string, affiliateId: string, status: string, occurredAt: string, ownerType: string|null, ownerId: string|int|null}
     */
    private function eventPayload(AffiliateOfferApplication $application, OfferRecord $offer, SiteRecord $site, bool $approved = false): array
    {
        return [
            'applicationId' => (string) $application->getKey(),
            'offerId' => $offer->id,
            'offerName' => $offer->name,
            'siteId' => $site->id,
            'affiliateId' => (string) $application->affiliate_id,
            'status' => $application->status->value,
            'occurredAt' => ($approved ? $application->approved_at ?? $application->updated_at : $application->updated_at)->toIso8601String(),
            'ownerType' => $site->ownerType,
            'ownerId' => $site->ownerId,
        ];
    }

    /** @return array{OfferRecord, SiteRecord} */
    private function lockEnrollmentScope(OfferRecord $offer, SiteRecord $site, int $connectionIdentity): array
    {
        $lockedOffer = $this->catalog->lockOfferUnscoped($offer->id, $connectionIdentity);
        $lockedSite = $this->sites->lockSiteUnscoped($site->id, $connectionIdentity);

        if ($lockedOffer === null || $lockedSite === null
            || $lockedOffer->status !== OfferStatus::Published
            || ! $lockedSite->isVerified()
            || $lockedOffer->siteId !== $site->id
            || $lockedOffer->managedProgramId !== $offer->managedProgramId
            || $lockedOffer->payoutOperator !== $offer->payoutOperator
            || $lockedSite->ownerType !== $site->ownerType
            || (string) $lockedSite->ownerId !== (string) $site->ownerId) {
            throw new RuntimeException('Offer or merchant scope changed during enrollment.');
        }

        return [$lockedOffer, $lockedSite];
    }

    private function joinManagedProgram(OfferRecord $offer, SiteRecord $site, string $affiliateId, ?Model $affiliateOwner, int $connectionIdentity): void
    {
        if ($offer->managedProgramId === null) {
            return;
        }

        if (! app()->bound(ManagedProgramEnrollment::class)) {
            throw AffiliatesNotInstalled::forFeature('managed program enrollment');
        }

        OwnerContext::withOwner($affiliateOwner, fn () => app(ManagedProgramEnrollment::class)->join(
            $offer->managedProgramId,
            $affiliateId,
            $site->ownerType,
            $site->ownerId,
            $site->id,
            $offer->id,
            $offer->payoutOperator->value,
            $connectionIdentity,
        ));
    }

    private function consumeInvitation(?AffiliateOfferInvitation $invitation): void
    {
        if ($invitation !== null && (! $invitation->isActive() || ! $invitation->update(['accepted_at' => CarbonImmutable::now()]))) {
            throw new RuntimeException('Invitation acceptance was cancelled or is no longer valid.');
        }
    }

    private function activeInvitation(OfferRecord $offer, string $affiliateId, ?string $token): ?AffiliateOfferInvitation
    {
        $query = AffiliateOfferInvitation::query()
            ->withoutGlobalScopes()
            ->where('offer_id', $offer->id)
            ->whereNull('revoked_at')
            ->whereNull('accepted_at')
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now());
            });

        if ($token !== null && $token !== '') {
            $query->where('token', $token)
                ->where(fn ($query) => $query->whereNull('affiliate_id')->orWhere('affiliate_id', $affiliateId));
        } else {
            $query->where('affiliate_id', $affiliateId);
        }

        $invitation = $query->lockForUpdate()->first();

        return $invitation instanceof AffiliateOfferInvitation ? $invitation : null;
    }

    private static function isUniqueConstraintViolation(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }
}
