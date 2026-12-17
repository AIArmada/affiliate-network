<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\CreatorPayoutEvidenceReader;
use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;
use Carbon\CarbonImmutable;

final readonly class AffiliatesPayoutEvidenceReader implements CreatorPayoutEvidenceReader
{
    public function __construct(private object | string $source) {}

    /** @return list<CreatorPayoutEvidence>|null */
    public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null, ?CarbonImmutable $asOf = null): ?array
    {
        if (! is_callable([$this->source, 'forSourceReference'])) {
            return null;
        }

        $rows = call_user_func([$this->source, 'forSourceReference'], $externalReference, $asOf);

        if (! is_array($rows)) {
            return null;
        }

        $root = null;
        $rootSeen = false;
        $adjustments = [];
        $seenConversions = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                return null;
            }

            if (! array_key_exists('accepted_external_leg_id', $row) || ! array_key_exists('source_ref', $row)) {
                return null;
            }

            if (($row['affiliate_id'] ?? null) !== $affiliateId
                || mb_strtoupper((string) ($row['currency'] ?? '')) !== mb_strtoupper($currency)
                || ($row['source_reference'] ?? null) !== $externalReference
                || ($managedProgramId !== null && ($row['program_id'] ?? null) !== $managedProgramId)) {
                continue;
            }

            if ($row['accepted_external_leg_id'] !== $legId) {
                continue;
            }

            if ($sourceReference !== null && $row['source_ref'] !== $sourceReference) {
                continue;
            }

            $conversionId = $row['conversion_id'] ?? null;

            if (! is_string($conversionId) || $conversionId === '' || isset($seenConversions[$conversionId])) {
                return null;
            }

            $seenConversions[$conversionId] = true;
            $type = (string) ($row['conversion_type'] ?? 'purchase');
            $isRoot = ! in_array($type, ['adjustment', 'reversal'], true);

            if ($isRoot) {
                if ($rootSeen) {
                    return null;
                }

                $rootSeen = true;
            }

            $linked = $row['allocation_linked'] ?? null;
            $valid = $row['allocation_valid'] ?? null;
            $verified = $row['verified_paid_minor'] ?? null;

            if (! is_bool($linked) || ! is_bool($valid) || ($linked && ! $valid)
                || ! is_int($verified) || ($verified !== 0 && ! $linked)
                || ($linked && ($row['payout_status'] ?? null) === 'completed' && $verified === 0 && ($row['commission_minor'] ?? null) !== 0)) {
                return null;
            }

            if ($verified === 0) {
                continue;
            }

            $paidAt = $row['verified_paid_at'] ?? null;
            $confirmation = $row['settlement_confirmation_key'] ?? null;
            $payoutId = $row['payout_id'] ?? null;
            if (! is_string($paidAt) || $paidAt === ''
                || ! is_string($confirmation) || $confirmation === ''
                || ! is_string($payoutId) || $payoutId === ''
                || ($row['payout_status'] ?? null) !== 'completed') {
                return null;
            }

            $evidence = new CreatorPayoutEvidence(
                $legId,
                $externalReference,
                $verified,
                mb_strtoupper($currency),
                CarbonImmutable::parse($paidAt),
                $confirmation,
            );

            if ($type === 'adjustment' || $type === 'reversal') {
                $adjustments[] = $evidence;
            } else {
                $root = $evidence;
            }
        }

        if (! $rootSeen) {
            return $adjustments === [] ? [] : null;
        }

        return $root === null ? $adjustments : [$root, ...$adjustments];
    }
}
