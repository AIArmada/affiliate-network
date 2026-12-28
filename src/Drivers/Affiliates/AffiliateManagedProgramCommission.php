<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Exceptions\ProgramPolicyAcceptanceRequired as AffiliateProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionLineSchedule;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionPricingContextReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiaryReader;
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
        private ConversionPricingContextReader $pricingContexts,
        private ConversionBeneficiaryReader $beneficiaries,
    ) {}

    public function assertProgram(string $programId, ?string $ownerType, string | int | null $ownerId, int $connectionIdentity): void
    {
        if (($ownerType === null) !== ($ownerId === null) || ! $this->programs->existsForOwner($programId, $ownerType, $ownerId, $connectionIdentity)) {
            throw new InvalidArgumentException('The managed affiliate program does not belong to the merchant scope.');
        }
    }

    public function assertEligible(string $programId, ?string $ownerType, string | int | null $ownerId, string $affiliateId, ?string $currency, CarbonImmutable $occurredAt, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference, bool $lock = true): ?string
    {
        $profile = $lock
            ? $this->profiles->lock($affiliateId, $connectionIdentity)
            : $this->profiles->find($affiliateId, $connectionIdentity);

        if ($profile === null || ! $profile->canBeAttributed) {
            throw new InvalidArgumentException('Managed promotion requires an attributable affiliate profile.');
        }

        $this->assertProgram($programId, $ownerType, $ownerId, $connectionIdentity);

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled && $ownerType !== null && $ownerId !== null
            && ($profile->reference->ownerType !== $ownerType || $profile->reference->ownerId !== (string) $ownerId)) {
            $scope = new ProgramParticipationScope($siteId, $offerId, $operatorReference);
            $eligible = $lock
                ? $this->participation->lockEligible($affiliateId, $programId, $scope, $occurredAt, $connectionIdentity)
                : $this->participation->eligible($affiliateId, $programId, $scope, $occurredAt);

            if ($eligible->programOwnerType !== $ownerType || $eligible->programOwnerId !== (string) $ownerId
                || ($currency !== null && $eligible->terms->currency !== mb_strtoupper($currency))) {
                throw new InvalidArgumentException('Managed participation requires matching merchant and currency.');
            }

            return $eligible->grantId;
        }

        $terms = $this->programs->commissionTerms($programId, $connectionIdentity, $occurredAt, $lock);

        if ($lock) {
            $membership = $this->memberships->lockForEligibility($affiliateId, $programId, $connectionIdentity);

            if (! $terms->active || ($currency !== null && $terms->currency !== mb_strtoupper($currency))
                || $membership === null || ! $membership->active || $membership->approvedAt === null
                || CarbonImmutable::parse($membership->approvedAt)->greaterThan($occurredAt)) {
                throw new InvalidArgumentException('Managed promotion requires an active program, matching currency and approved membership.');
            }
        } elseif (! $terms->active || ($currency !== null && $terms->currency !== mb_strtoupper($currency))
            || ! $this->memberships->isActiveAt($affiliateId, $programId, $occurredAt)) {
            throw new InvalidArgumentException('Managed promotion requires an active program, matching currency and approved membership.');
        }

        return null;
    }

    /**
     * @param  array{lines: list<array<string, mixed>>, order_discount_minor: int, order_shipping_minor: int, subtotal_minor: int, customer_type: string|null, customer_id: string|null, order_owner_type: string|null, order_owner_id: string|null, renewal_of: string|null, subscription_reference: string|null, conversion_type: string, source_event_id: string|null, external_reference: string|null}|null  $pricingFacts
     * @return array{commission: int, schedule: array<string, mixed>, grantId: string|null, pricingContext: array<string, mixed>}
     */
    public function resolve(string $programId, ?string $ownerType, string | int | null $ownerId, ?string $subjectType, ?string $subjectKey, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference, ?array $pricingFacts = null): array
    {
        $grantId = $this->assertEligible($programId, $ownerType, $ownerId, $affiliateId, $currency, $occurredAt, $connectionIdentity, $siteId, $offerId, $operatorReference);
        $scope = $grantId === null ? null : new ProgramParticipationScope($siteId, $offerId, $operatorReference);

        $context = [
            'program_id' => $programId,
            'event_type' => $eventType,
        ];

        $subjectContext = [
            'subject_type' => $subjectType,
            'subject_key' => $subjectKey,
        ];

        if ($subjectType === 'product') {
            $subjectContext['product_id'] = $subjectKey;
        } elseif ($subjectType === 'category') {
            $subjectContext['category_id'] = $subjectKey;
        }

        $pricingContext = [];

        try {
            if ($pricingFacts !== null) {
                $pricingContext = $this->buildPricingContext($affiliateId, $pricingFacts, $programId, $eventType, $occurredAt, $connectionIdentity);
                $context = array_merge($pricingContext, $context);

                if ($pricingFacts['lines'] !== [] && (bool) config('affiliates.commissions.line_pricing.enabled', true)) {
                    $result = $this->commissions->calculateForOrderLines(
                        $affiliateId,
                        $pricingFacts['lines'],
                        (int) $pricingFacts['order_discount_minor'],
                        (int) $pricingFacts['order_shipping_minor'],
                        $context,
                        $occurredAt,
                        $scope,
                        $commit,
                    );
                    $schedule = $result->metadata['schedule'] ?? null;

                    if (! is_array($schedule)) {
                        throw new InvalidArgumentException('Managed commission calculation did not return accepted line terms.');
                    }

                    $accepted = CommissionLineSchedule::fromArray($schedule)->withOriginalRevenue($revenueMinor);

                    return ['commission' => $result->finalTotalMinor, 'schedule' => $accepted->toArray(), 'grantId' => $grantId, 'pricingContext' => $pricingContext];
                }

                $basisMinor = (int) $pricingFacts['subtotal_minor'];
                $aggregateContext = array_merge($context, $subjectContext);
                $result = $commit
                    ? $this->commissions->calculate($affiliateId, $basisMinor, $aggregateContext, $occurredAt, $scope)
                    : $this->commissions->quote($affiliateId, $basisMinor, $aggregateContext, $occurredAt, $scope);
                $schedule = $result->metadata['schedule'] ?? null;

                if (! is_array($schedule)) {
                    throw new InvalidArgumentException('Managed commission calculation did not return accepted terms.');
                }

                $schedule = CommissionSchedule::fromArray($schedule)->withOriginals($basisMinor, $revenueMinor)->toArray();

                return ['commission' => $result->finalCommissionMinor, 'schedule' => $schedule, 'grantId' => $grantId, 'pricingContext' => $pricingContext];
            }

            $context = array_merge($context, $subjectContext);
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

        return ['commission' => $result->finalCommissionMinor, 'schedule' => CommissionSchedule::fromArray($schedule)->toArray(), 'grantId' => $grantId, 'pricingContext' => $pricingContext];
    }

    /** @param array<string, mixed> $schedule */
    public function reprice(array $schedule, int $revenueMinor): int
    {
        if ($revenueMinor < 0) {
            throw new InvalidArgumentException('Commission revenue must not be negative.');
        }

        $mode = $schedule['mode'] ?? null;

        if ($mode === 'order_lines') {
            return CommissionLineSchedule::fromArray($schedule)->reprice($revenueMinor);
        }

        if ($mode !== null) {
            throw new InvalidArgumentException('Accepted commission terms are invalid.');
        }

        return CommissionSchedule::fromArray($schedule)->reprice($revenueMinor);
    }

    /**
     * @param  array{lines: list<array<string, mixed>>, order_discount_minor: int, order_shipping_minor: int, subtotal_minor: int, customer_type: string|null, customer_id: string|null, order_owner_type: string|null, order_owner_id: string|null, renewal_of: string|null, subscription_reference: string|null, conversion_type: string, source_event_id: string|null, external_reference: string|null}  $facts
     * @return array<string, mixed>
     */
    private function buildPricingContext(string $affiliateId, array $facts, string $programId, string $eventType, CarbonImmutable $occurredAt, int $connectionIdentity): array
    {
        $beneficiary = $this->beneficiaries->find($affiliateId, $connectionIdentity, includeGlobal: true);

        if ($beneficiary === null) {
            throw new InvalidArgumentException('Managed promotion requires an attributable affiliate profile.');
        }

        $customerType = self::nullableString($facts['customer_type'] ?? null);
        $customerId = self::nullableString($facts['customer_id'] ?? null);
        $sourceEventId = self::nullableString($facts['source_event_id'] ?? null);
        $payload = [
            'renewal_of' => self::nullableString($facts['renewal_of'] ?? null),
            'subscription_reference' => self::nullableString($facts['subscription_reference'] ?? null),
            'external_reference' => self::nullableString($facts['external_reference'] ?? null),
            'event_id' => $sourceEventId,
            'metadata' => ['order_id' => $sourceEventId],
        ];

        if ($sourceEventId !== null && $sourceEventId !== '') {
            $payload['conversion_classification'] = $this->pricingContexts->orderEvidence(
                self::nullableString($facts['order_owner_type'] ?? null),
                self::nullableString($facts['order_owner_id'] ?? null),
                $customerType,
                $customerId,
                $sourceEventId,
                $occurredAt,
                $connectionIdentity,
            );
        }

        $conversionType = mb_strtolower(self::nullableString($facts['conversion_type']) ?? 'purchase');

        return $this->pricingContexts->build($beneficiary, $payload, $conversionType, $eventType, $customerType, $customerId, $programId, $occurredAt);
    }

    private static function nullableString(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = mb_trim($value);

            return $value === '' ? null : $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }
}
