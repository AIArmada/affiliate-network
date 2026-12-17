<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Exceptions\ProgramPolicyAcceptanceRequired as AffiliateProgramPolicyAcceptanceRequired;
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

                    if (! is_array($schedule) || ($schedule['mode'] ?? null) !== 'order_lines' || ! is_array($schedule['lines'] ?? null)) {
                        throw new InvalidArgumentException('Managed commission calculation did not return accepted line terms.');
                    }

                    $schedule['original_revenue_minor'] = $revenueMinor;
                    $schedule['final_commission_minor'] = $result->finalTotalMinor;

                    return ['commission' => $result->finalTotalMinor, 'schedule' => $schedule, 'grantId' => $grantId, 'pricingContext' => $pricingContext];
                }

                $basisMinor = (int) $pricingFacts['subtotal_minor'];
                $result = $commit
                    ? $this->commissions->calculate($affiliateId, $basisMinor, $context, $occurredAt, $scope)
                    : $this->commissions->quote($affiliateId, $basisMinor, $context, $occurredAt, $scope);
                $schedule = $result->metadata['schedule'] ?? null;

                if (! is_array($schedule)) {
                    throw new InvalidArgumentException('Managed commission calculation did not return accepted terms.');
                }

                $schedule = CommissionSchedule::fromArray($schedule)->toArray();
                $schedule['original_revenue_minor'] = $revenueMinor;
                $schedule['original_basis_minor'] = $basisMinor;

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

        if ($revenueMinor === 0) {
            return 0;
        }

        if (($schedule['mode'] ?? null) === 'order_lines' && is_array($schedule['lines'] ?? null)) {
            return $this->repriceLines($schedule, $revenueMinor);
        }

        $originalRevenue = $schedule['original_revenue_minor'] ?? null;
        $originalBasis = $schedule['original_basis_minor'] ?? null;

        if (is_int($originalRevenue) && is_int($originalBasis) && $originalRevenue > 0) {
            $scaledBasis = self::scaleMinor($originalBasis, $revenueMinor, $originalRevenue);

            return CommissionSchedule::fromArray($schedule)->evaluate($scaledBasis)['final'];
        }

        return CommissionSchedule::fromArray($schedule)->evaluate($revenueMinor)['final'];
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

    /** @param array<string, mixed> $schedule */
    private function repriceLines(array $schedule, int $revenueMinor): int
    {
        $originalRevenue = $schedule['original_revenue_minor'] ?? null;

        if (! is_int($originalRevenue) || $originalRevenue <= 0) {
            throw new InvalidArgumentException('Accepted line commission terms do not record the original revenue.');
        }

        $defaultType = CommissionType::from((string) ($schedule['default_type'] ?? CommissionType::Percentage->value));
        $defaultValue = (int) ($schedule['default_value'] ?? 0);
        $tierRate = is_int($schedule['tier_rate'] ?? null) ? $schedule['tier_rate'] : null;
        $minimum = (int) ($schedule['minimum'] ?? 0);
        $maximum = is_int($schedule['maximum'] ?? null) ? $schedule['maximum'] : null;
        $promotions = is_array($schedule['promotions'] ?? null) ? $schedule['promotions'] : [];
        $lines = is_array($schedule['lines'] ?? null) ? $schedule['lines'] : [];

        $fixedApplied = [];
        $remainingFixedDefault = $defaultType === CommissionType::Fixed ? $defaultValue : 0;
        $eventBase = 0;
        $eventVolume = 0;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException('Accepted line commission terms are invalid.');
            }

            $basis = self::scaleMinor(max(0, (int) ($line['basis_minor'] ?? 0)), $revenueMinor, $originalRevenue);
            $type = CommissionType::from((string) ($line['commission_type'] ?? $defaultType->value));
            $value = (int) ($line['commission_value'] ?? $defaultValue);
            $ruleId = is_string($line['rule_id'] ?? null) ? $line['rule_id'] : null;

            if ($type === CommissionType::Fixed) {
                $fixedKey = $ruleId ?? '__default__';

                if ($revenueMinor === 0 || isset($fixedApplied[$fixedKey])) {
                    $base = 0;
                } else {
                    $fixedApplied[$fixedKey] = true;
                    $base = $value;
                }
            } else {
                $base = self::pricePercentage($value, $basis);
            }

            $volume = 0;

            if ($tierRate !== null) {
                $tierMinor = self::pricePercentage($tierRate, $basis);
                $defaultPrice = $defaultType === CommissionType::Percentage
                    ? self::pricePercentage($defaultValue, $basis)
                    : min($tierMinor, $remainingFixedDefault);

                if ($defaultType === CommissionType::Fixed) {
                    $remainingFixedDefault -= $defaultPrice;
                }

                $volume = max(0, $tierMinor - $defaultPrice);
            }

            $eventBase += $base;
            $eventVolume += $volume;
        }

        $promotionTotal = 0;

        foreach ($promotions as $promotion) {
            if (! is_array($promotion)) {
                continue;
            }

            $promotionTotal += match ((string) ($promotion['type'] ?? '')) {
                'percentage' => self::pricePercentage((int) ($promotion['value'] ?? 0), $eventBase),
                'flat' => $revenueMinor === 0 ? 0 : (int) ($promotion['value'] ?? 0),
                'multiplier' => self::scaleMinor($eventBase, (int) ($promotion['value'] ?? 100) - 100, 100),
                default => 0,
            };
        }

        $amount = $eventBase + $eventVolume + $promotionTotal;
        $bounded = $amount < 0 ? 0 : $amount;

        if ($maximum !== null && $bounded > $maximum) {
            $bounded = $maximum;
        }

        return $amount === 0 ? 0 : max($minimum, $bounded);
    }

    private static function scaleMinor(int $amountMinor, int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            throw new InvalidArgumentException('Commission scaling requires a positive denominator.');
        }

        $product = $amountMinor * $numerator;

        if ($product >= 0) {
            return intdiv(2 * $product + $denominator, 2 * $denominator);
        }

        return -intdiv(-2 * $product + $denominator, 2 * $denominator);
    }

    private static function pricePercentage(int $value, int $amountMinor): int
    {
        return self::scaleMinor($amountMinor, $value, 10000);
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
