<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Exceptions\ProgramPolicyAcceptanceRequired as AffiliateProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class AffiliateManagedProgramCommission implements ManagedProgramCommission
{
    public function __construct(
        private ProgramReferenceReader $programs,
        private ProgramMembershipReader $memberships,
        private CommissionRuleCalculation $commissions,
        private AffiliateProfileReader $profiles,
        private ProgramParticipationReader $participation,
    ) {}

    public function assertProgram(string $programId, ?string $ownerType, string | int | null $ownerId, int $connectionIdentity): void
    {
        if (($ownerType === null) !== ($ownerId === null) || ! $this->programs->existsForOwner($programId, $ownerType, $ownerId, $connectionIdentity)) {
            throw new InvalidArgumentException('The managed affiliate program does not belong to the merchant scope.');
        }
    }

    public function assertEligible(string $programId, ?string $ownerType, string | int | null $ownerId, string $affiliateId, ?string $currency, CarbonImmutable $occurredAt, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference): ?string
    {
        $profile = $this->profiles->lock($affiliateId, $connectionIdentity);

        if ($profile === null || ! $profile->canBeAttributed) {
            throw new InvalidArgumentException('Managed promotion requires an attributable affiliate profile.');
        }

        $this->assertProgram($programId, $ownerType, $ownerId, $connectionIdentity);

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled && $ownerType !== null && $ownerId !== null
            && ($profile->reference->ownerType !== $ownerType || $profile->reference->ownerId !== (string) $ownerId)) {
            $eligible = $this->participation->lockEligible($affiliateId, $programId, new ProgramParticipationScope($siteId, $offerId, $operatorReference), $occurredAt, $connectionIdentity);

            if ($eligible->programOwnerType !== $ownerType || $eligible->programOwnerId !== (string) $ownerId
                || ($currency !== null && $eligible->terms->currency !== mb_strtoupper($currency))) {
                throw new InvalidArgumentException('Managed participation requires matching merchant and currency.');
            }

            return $eligible->grantId;
        }

        $terms = $this->programs->commissionTerms($programId, $connectionIdentity, $occurredAt);
        $membership = $this->memberships->lockForEligibility($affiliateId, $programId, $connectionIdentity);

        if (! $terms->active || ($currency !== null && $terms->currency !== mb_strtoupper($currency))
            || $membership === null || ! $membership->active || $membership->approvedAt === null
            || CarbonImmutable::parse($membership->approvedAt)->greaterThan($occurredAt)) {
            throw new InvalidArgumentException('Managed promotion requires an active program, matching currency and approved membership.');
        }

        return null;
    }

    /** @return array{commission: int, schedule: array<string, mixed>, grantId: string|null} */
    public function resolve(string $programId, ?string $ownerType, string | int | null $ownerId, ?string $subjectType, ?string $subjectKey, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference): array
    {
        $grantId = $this->assertEligible($programId, $ownerType, $ownerId, $affiliateId, $currency, $occurredAt, $connectionIdentity, $siteId, $offerId, $operatorReference);
        $scope = $grantId === null ? null : new ProgramParticipationScope($siteId, $offerId, $operatorReference);

        $context = [
            'program_id' => $programId,
            'event_type' => $eventType,
            'subject_type' => $subjectType,
            'subject_key' => $subjectKey,
        ];

        if ($subjectType === 'product') {
            $context['product_id'] = $subjectKey;
        } elseif ($subjectType === 'category') {
            $context['category_id'] = $subjectKey;
        }

        try {
            $result = $commit
                ? $this->commissions->calculate($affiliateId, $revenueMinor, $context, $occurredAt, $scope)
                : $this->commissions->quote($affiliateId, $revenueMinor, $context, $occurredAt, $scope);
        } catch (AffiliateProgramPolicyAcceptanceRequired $exception) {
            throw new ProgramPolicyAcceptanceRequired($exception->policyVersionId, $exception->affiliateId);
        }

        $schedule = $result->metadata['schedule'] ?? null;

        if (! is_array($schedule)) {
            throw new InvalidArgumentException('Managed commission calculation did not return accepted terms.');
        }

        return ['commission' => $result->finalCommissionMinor, 'schedule' => CommissionSchedule::fromArray($schedule)->toArray(), 'grantId' => $grantId];
    }

    /** @param array<string, mixed> $schedule */
    public function reprice(array $schedule, int $revenueMinor): int
    {
        return CommissionSchedule::fromArray($schedule)->evaluate($revenueMinor)['final'];
    }
}
