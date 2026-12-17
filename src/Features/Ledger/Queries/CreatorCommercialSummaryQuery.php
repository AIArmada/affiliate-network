<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Contracts\CreatorPayoutEvidenceReader;
use AIArmada\AffiliateNetwork\Data\CreatorCommercialSummary;
use AIArmada\AffiliateNetwork\Data\CreatorEarningsBreakdown;
use AIArmada\AffiliateNetwork\Data\CreatorEarningsStatement;
use AIArmada\AffiliateNetwork\Data\CreatorObligationReconciliation;
use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\CreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class CreatorCommercialSummaryQuery
{
    public function __construct(
        private ?CreatorPayoutEvidenceReader $payoutEvidence = null,
    ) {}

    /** @return array<string, CreatorCommercialSummary> */
    public function for(string $affiliateId): array
    {
        $legs = NetworkConversionLeg::query()->where('affiliate_id', $affiliateId);
        $rows = (clone $legs)
            ->selectRaw('UPPER(commission_currency) AS currency')
            ->selectRaw('SUM(CASE WHEN status = ? THEN payout_minor ELSE 0 END) AS pending_minor', [LegStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status = ? AND fulfilled_at IS NULL THEN payout_minor ELSE 0 END) AS unfulfilled_minor', [LegStatus::Posted->value])
            ->selectRaw('SUM(CASE WHEN status = ? AND fulfilled_at IS NOT NULL THEN payout_minor ELSE 0 END) AS recorded_fulfillment_minor', [LegStatus::Posted->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN payout_minor ELSE 0 END) AS reversed_minor', [LegStatus::Reversed->value])
            ->groupByRaw('UPPER(commission_currency)')
            ->toBase()
            ->get();

        $reversals = (clone $legs)
            ->where('status', LegStatus::Reversed->value)
            ->whereNotNull('metadata->reverses_id')
            ->whereIn('parent_leg_id', (clone $legs)->whereNull('parent_leg_id')->whereNotNull('fulfilled_at')->select('id'))
            ->selectRaw('UPPER(commission_currency) AS currency, SUM(payout_minor) AS reversal_minor')
            ->groupByRaw('UPPER(commission_currency)')
            ->toBase()
            ->pluck('reversal_minor', 'currency');

        $obligations = $this->obligations($affiliateId);
        $outstanding = [];
        $unmatched = [];
        $verifiedPaid = [];
        $partialPaid = [];
        $unknown = [];
        $overpaidTotals = [];
        $paid = [];
        $visibleRoots = (clone $legs)->whereNull('parent_leg_id')->get()->keyBy('id');
        $duplicateCounts = [];

        foreach ($obligations as $obligation) {
            $currency = $obligation->currency;
            $outstanding[$currency] = ($outstanding[$currency] ?? 0) + $obligation->outstandingMinor;
            $verifiedPaid[$currency] = ($verifiedPaid[$currency] ?? 0) + $obligation->verifiedPaidMinor;
            $partialPaid[$currency] = ($partialPaid[$currency] ?? 0) + ($obligation->partialPaid ? $obligation->verifiedPaidMinor : 0);
            $unknown[$currency] = ($unknown[$currency] ?? false) || $obligation->paidEvidenceUnknown;
            $overpaidTotals[$currency] = ($overpaidTotals[$currency] ?? 0) + $obligation->overpaidMinor;

            if ($obligation->payoutOperator === PayoutOperator::HostManual) {
                $paid[$currency] = ($paid[$currency] ?? 0) + $obligation->verifiedPaidMinor;

                $references = array_count_values($obligation->paymentReferences);

                foreach ($references as $count) {
                    if ($count > 1) {
                        $duplicateCounts[$currency] = ($duplicateCounts[$currency] ?? 0) + 1;
                    }
                }
            }
        }

        foreach (CreatorPayment::query()->where('affiliate_id', $affiliateId)->lazyById(500) as $payment) {
            $root = $visibleRoots->get($payment->leg_id);
            $paymentCurrency = mb_strtoupper($payment->currency);

            if (! $root instanceof NetworkConversionLeg || ! $payment->matchesLeg($root)) {
                $unmatched[$paymentCurrency] = ($unmatched[$paymentCurrency] ?? 0) + $payment->amount_minor;
            }
        }

        $summaries = [];

        $rowsByCurrency = $rows->keyBy('currency');
        $currencies = array_unique([...$rowsByCurrency->keys()->all(), ...array_keys($unmatched)]);

        foreach ($currencies as $currency) {
            $row = $rowsByCurrency->get($currency);
            $summaries[$currency] = new CreatorCommercialSummary(
                currency: $currency,
                pendingMinor: (int) ($row->pending_minor ?? 0),
                unfulfilledMinor: (int) ($row->unfulfilled_minor ?? 0),
                recordedFulfillmentMinor: (int) ($row->recorded_fulfillment_minor ?? 0),
                reversedMinor: (int) ($row->reversed_minor ?? 0),
                postFulfillmentReversalMinor: (int) ($reversals[$currency] ?? 0),
                verifiedHostPaidMinor: (int) ($paid[$currency] ?? 0),
                payableMinor: (int) ($row->unfulfilled_minor ?? 0),
                ledgerFulfilledMinor: (int) ($row->recorded_fulfillment_minor ?? 0),
                verifiedPaidMinor: (int) ($verifiedPaid[$currency] ?? 0),
                outstandingMinor: (int) ($outstanding[$currency] ?? 0),
                partialPaidMinor: (int) ($partialPaid[$currency] ?? 0),
                unmatchedPaymentMinor: (int) ($unmatched[$currency] ?? 0),
                duplicatePaymentCount: (int) ($duplicateCounts[$currency] ?? 0),
                paidEvidenceUnknown: (bool) ($unknown[$currency] ?? false),
                overpaidMinor: (int) ($overpaidTotals[$currency] ?? 0),
            );
        }

        return $summaries;
    }

    /**
     * @return list<CreatorObligationReconciliation>
     */
    public function obligations(string $affiliateId, ?string $currency = null): array
    {
        $query = NetworkConversionLeg::query()
            ->where('affiliate_id', $affiliateId)
            ->whereNull('parent_leg_id')
            ->orderBy('occurred_at')
            ->orderBy('id');

        if ($currency !== null && $currency !== '') {
            $query->where('commission_currency', mb_strtoupper($currency));
        }

        $roots = $query->get();
        $rootIds = $roots->modelKeys();
        $adjustments = $this->childrenFor($rootIds);
        $manualPayments = $this->paymentsFor($affiliateId, $rootIds);
        $result = [];
        $now = CarbonImmutable::now();

        foreach ($roots as $root) {
            $rootKey = (string) $root->getKey();
            $children = $adjustments->get($rootKey, collect())->filter(fn (NetworkConversionLeg $child): bool => $this->matchesRoot($child, $root));
            $payments = $manualPayments->get($rootKey, collect());
            $ledgerEvidence = $root->payout_operator === PayoutOperator::AffiliateLedger
                ? $this->ledgerEvidenceFor($root, $now)
                : [];

            $result[] = $this->reconcile($root, $children, $payments, $ledgerEvidence, $now);
        }

        return $result;
    }

    /**
     * @param  array<int, int|string>  $rootIds
     * @return Collection<int|string, Collection<int, NetworkConversionLeg>>
     */
    private function childrenFor(array $rootIds): Collection
    {
        return NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereIn('parent_leg_id', $rootIds)
            ->whereIn('status', [LegStatus::Pending->value, LegStatus::Posted->value, LegStatus::Reversed->value])
            ->get()
            ->toBase()
            ->groupBy('parent_leg_id');
    }

    /**
     * @param  array<int, int|string>  $rootIds
     * @return Collection<int|string, Collection<int, CreatorPayment>>
     */
    private function paymentsFor(string $affiliateId, array $rootIds): Collection
    {
        return CreatorPayment::query()->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)
            ->whereIn('leg_id', $rootIds)
            ->get()->toBase()->groupBy('leg_id');
    }

    private function matchesRoot(NetworkConversionLeg $child, NetworkConversionLeg $root): bool
    {
        return $child->parent_leg_id === (string) $root->getKey()
            && $child->affiliate_id === $root->affiliate_id
            && $child->site_id === $root->site_id
            && $child->offer_id === $root->offer_id
            && $child->commission_currency === $root->commission_currency
            && $child->payout_operator === $root->payout_operator
            && ($child->adjustment_sequence !== null || ($child->status === LegStatus::Reversed && ($child->metadata['reverses_id'] ?? null) === (string) $root->getKey()));
    }

    /** @return list<CreatorPayoutEvidence>|null */
    private function ledgerEvidenceFor(NetworkConversionLeg $root, CarbonImmutable $cutoff): ?array
    {
        $rootKey = (string) $root->getKey();
        $currency = mb_strtoupper($root->commission_currency);
        $sourceReference = LedgerSourceRef::forLeg($root->link_id, $root->coupon_code, (string) $root->offer_id, $root->site_id);
        $evidence = $this->payoutEvidence?->payoutsForObligation($root->affiliate_id, $rootKey, $root->external_reference, $currency, $sourceReference, $root->managed_program_id, $cutoff);

        if ($evidence === null) {
            return null;
        }

        $valid = [];

        foreach ($evidence as $item) {
            if ($item->legId !== $rootKey || $item->currency !== $currency || $item->externalReference !== $root->external_reference
                || $item->paidAt->lt($root->occurred_at) || $item->paidAt->isFuture() || mb_trim($item->reference) === '') {
                return null;
            }

            if ($item->paidAt->lte($cutoff)) {
                $valid[] = $item;
            }
        }

        return $valid;
    }

    /**
     * @param  Collection<int, NetworkConversionLeg>  $children
     * @param  Collection<int, CreatorPayment>  $payments
     * @param  list<CreatorPayoutEvidence>|null  $ledgerEvidence
     */
    private function reconcile(NetworkConversionLeg $root, Collection $children, Collection $payments, ?array $ledgerEvidence, CarbonImmutable $cutoff): CreatorObligationReconciliation
    {
        $rootKey = (string) $root->getKey();
        $status = $root->status;
        $net = (int) $root->payout_minor;
        $reversed = false;
        $hasReversal = false;

        foreach ($children as $child) {
            $isReversal = $child->adjustment_sequence === null && $child->status === LegStatus::Reversed;
            $hasReversal = $hasReversal || $isReversal;
            if ($child->occurred_at->lte($cutoff)) {
                $net += (int) $child->payout_minor;
                $reversed = $reversed || $isReversal;
            }
        }

        if ($status === LegStatus::Reversed && $hasReversal && ! $reversed) {
            $status = $root->locked_at === null ? LegStatus::Pending : LegStatus::Posted;
        }

        if ($status === LegStatus::Posted && $root->locked_at !== null && $root->locked_at->gt($cutoff)) {
            $status = LegStatus::Pending;
        }

        $paid = 0;
        $grossPaid = 0;
        $refunded = 0;
        $references = [];

        if ($root->payout_operator === PayoutOperator::AffiliateLedger) {
            foreach ($ledgerEvidence ?? [] as $evidence) {
                if ($evidence->paidAt->lte($cutoff)) {
                    $paid += $evidence->amountMinor;
                    $grossPaid += max(0, $evidence->amountMinor);
                    $refunded += min(0, $evidence->amountMinor);
                    $references[] = $evidence->reference;
                }
            }
        } else {
            foreach ($payments as $payment) {
                if ($payment->matchesLeg($root) && $payment->confirmed_at->lte($cutoff)) {
                    $paid += $payment->amount_minor;
                    $grossPaid += $payment->amount_minor;
                    $references[] = $payment->reference;
                }
            }
        }

        $tracked = in_array($status, [LegStatus::Pending, LegStatus::Posted, LegStatus::Reversed], true);
        $net = $tracked ? max(0, $net) : 0;
        $openStatus = in_array($status, [LegStatus::Pending, LegStatus::Posted], true);
        $fulfilledAt = $root->fulfilled_at !== null && $root->fulfilled_at->lte($cutoff) ? $root->fulfilled_at : null;
        $bucket = match ($status) {
            LegStatus::Pending => 'pending',
            LegStatus::Posted => $fulfilledAt === null ? 'payable' : 'ledger_fulfilled',
            LegStatus::Reversed => 'reversed',
            LegStatus::Superseded => 'superseded',
            default => 'provisional',
        };

        return new CreatorObligationReconciliation(
            legId: $rootKey,
            siteId: (string) $root->site_id,
            offerId: (string) $root->offer_id,
            affiliateId: (string) $root->affiliate_id,
            currency: mb_strtoupper($root->commission_currency),
            payoutOperator: $root->payout_operator,
            statusBucket: $bucket,
            commissionMinor: (int) $root->commission_minor,
            netPayoutMinor: $net,
            verifiedPaidMinor: $paid,
            outstandingMinor: $openStatus ? max(0, $net - $paid) : 0,
            partialPaid: $openStatus && $paid > 0 && $paid < $net,
            occurredAt: $root->occurred_at,
            fulfilledAt: $fulfilledAt,
            agreementId: $root->agreement_id,
            agreementVersion: $root->agreement_version,
            paymentReferences: $references,
            paidEvidenceUnknown: $root->payout_operator === PayoutOperator::AffiliateLedger && $ledgerEvidence === null,
            grossPaidMinor: $grossPaid,
            refundedMinor: $refunded,
            overpaidMinor: $tracked ? max(0, $paid - $net) : 0,
        );
    }

    /**
     * @return list<CreatorEarningsBreakdown>
     */
    public function breakdown(string $affiliateId, ?string $currency = null): array
    {
        $grouped = [];
        $obligations = $this->obligations($affiliateId, $currency);

        foreach ($obligations as $obligation) {
            $key = $obligation->siteId . '|' . $obligation->offerId . '|' . $obligation->payoutOperator->value . '|' . $obligation->currency;
            $grouped[$key] ??= ['count' => 0, 'net' => 0, 'paid' => 0, 'outstanding' => 0];
            $grouped[$key]['count']++;
            $grouped[$key]['net'] += $obligation->netPayoutMinor;
            $grouped[$key]['paid'] += $obligation->verifiedPaidMinor;
            $grouped[$key]['outstanding'] += $obligation->outstandingMinor;
        }

        $result = [];

        foreach ($obligations as $obligation) {
            $key = $obligation->siteId . '|' . $obligation->offerId . '|' . $obligation->payoutOperator->value . '|' . $obligation->currency;

            if (isset($result[$key])) {
                continue;
            }

            $result[$key] = new CreatorEarningsBreakdown(
                siteId: $obligation->siteId,
                offerId: $obligation->offerId,
                payoutOperator: $obligation->payoutOperator,
                currency: $obligation->currency,
                obligations: $grouped[$key]['count'],
                netPayoutMinor: $grouped[$key]['net'],
                verifiedPaidMinor: $grouped[$key]['paid'],
                outstandingMinor: $grouped[$key]['outstanding'],
            );
        }

        return array_values($result);
    }

    public function statementForPeriod(string $affiliateId, string $currency, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): CreatorEarningsStatement
    {
        if ($periodStart->gt($periodEnd)) {
            throw new InvalidArgumentException('Statement period start must not follow its end.');
        }

        $currency = mb_strtoupper($currency);
        $roots = NetworkConversionLeg::query()
            ->where('affiliate_id', $affiliateId)
            ->whereNull('parent_leg_id')
            ->where('commission_currency', $currency)
            ->where('occurred_at', '<=', $periodEnd)
            ->whereNotIn('status', [LegStatus::Provisional->value, LegStatus::Superseded->value])
            ->get();
        $rootIds = $roots->modelKeys();
        $children = $this->childrenFor($rootIds);
        $payments = $this->paymentsFor($affiliateId, $rootIds);
        $ledgerEvidence = [];

        foreach ($roots as $root) {
            $rootKey = (string) $root->getKey();
            $children->put($rootKey, $children->get($rootKey, collect())->filter(fn (NetworkConversionLeg $child): bool => $this->matchesRoot($child, $root)));

            if ($root->payout_operator !== PayoutOperator::AffiliateLedger) {
                continue;
            }

            $evidence = $this->ledgerEvidenceFor($root, $periodEnd);

            if ($evidence === null) {
                throw new RuntimeException('AffiliateLedger payout evidence cannot be attested for statement period edges.');
            }

            $ledgerEvidence[$rootKey] = $evidence;
        }

        $before = static fn (CarbonImmutable $at, CarbonImmutable $cutoff, bool $inclusive): bool => $inclusive ? $at->lte($cutoff) : $at->lt($cutoff);

        $entitlementAsOf = function (NetworkConversionLeg $root, CarbonImmutable $cutoff, bool $inclusive) use ($children, $before): int {
            if (! $before($root->occurred_at, $cutoff, $inclusive)) {
                return 0;
            }

            $net = (int) $root->payout_minor;

            foreach ($children->get((string) $root->getKey(), collect()) as $child) {
                if (($child->adjustment_sequence !== null || $child->status === LegStatus::Reversed) && $before($child->occurred_at, $cutoff, $inclusive)) {
                    $net += (int) $child->payout_minor;
                }
            }

            return $net;
        };

        $paidAsOf = function (NetworkConversionLeg $root, CarbonImmutable $cutoff, bool $inclusive) use ($payments, $ledgerEvidence, $before): int {
            $paid = 0;
            $rootKey = (string) $root->getKey();

            foreach ($payments->get($rootKey, collect()) as $payment) {
                if ($payment->matchesLeg($root) && $before($payment->confirmed_at, $cutoff, $inclusive)) {
                    $paid += (int) $payment->amount_minor;
                }
            }

            foreach ($ledgerEvidence[$rootKey] ?? [] as $evidence) {
                if ($before($evidence->paidAt, $cutoff, $inclusive)) {
                    $paid += $evidence->amountMinor;
                }
            }

            return $paid;
        };

        $asOf = function (CarbonImmutable $cutoff, bool $inclusive) use ($roots, $entitlementAsOf, $paidAsOf): array {
            $outstanding = 0;
            $overpaid = 0;

            foreach ($roots as $root) {
                $net = $entitlementAsOf($root, $cutoff, $inclusive) - $paidAsOf($root, $cutoff, $inclusive);
                $outstanding += max(0, $net);
                $overpaid += max(0, -$net);
            }

            return [$outstanding, $overpaid];
        };

        [$opening, $openingOverpaid] = $asOf($periodStart, false);
        [$closing, $closingOverpaid] = $asOf($periodEnd, true);
        $earned = 0;
        $reversed = 0;

        foreach ($roots as $root) {
            if ($root->occurred_at->betweenIncluded($periodStart, $periodEnd)) {
                $earned += (int) $root->payout_minor;
            }
        }

        foreach ($roots as $root) {
            foreach ($children->get((string) $root->getKey(), collect()) as $child) {
                if (! $child->occurred_at->betweenIncluded($periodStart, $periodEnd)) {
                    continue;
                }

                $payoutMinor = (int) $child->payout_minor;

                if ($child->adjustment_sequence !== null) {
                    $earned += $payoutMinor;
                } elseif ($child->status === LegStatus::Reversed && isset($child->metadata['reverses_id'])) {
                    $reversed += abs($payoutMinor);
                }
            }
        }

        $paidInPeriod = 0;

        foreach ($roots as $root) {
            $rootKey = (string) $root->getKey();

            foreach ($payments->get($rootKey, collect()) as $payment) {
                if ($payment->matchesLeg($root) && $payment->confirmed_at->betweenIncluded($periodStart, $periodEnd)) {
                    $paidInPeriod += (int) $payment->amount_minor;
                }
            }

            foreach ($ledgerEvidence[$rootKey] ?? [] as $evidence) {
                if ($evidence->paidAt->betweenIncluded($periodStart, $periodEnd)) {
                    $paidInPeriod += $evidence->amountMinor;
                }
            }
        }

        $periodObligations = [];

        foreach ($roots as $root) {
            if (! $root->occurred_at->betweenIncluded($periodStart, $periodEnd)) {
                continue;
            }

            $rootKey = (string) $root->getKey();
            $periodObligations[] = $this->reconcile($root, $children->get($rootKey, collect()), $payments->get($rootKey, collect()), $ledgerEvidence[$rootKey] ?? [], $periodEnd);
        }

        return new CreatorEarningsStatement(
            affiliateId: $affiliateId,
            currency: $currency,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            openingOutstandingMinor: $opening,
            earnedMinor: $earned,
            reversedMinor: $reversed,
            verifiedPaidInPeriodMinor: $paidInPeriod,
            closingOutstandingMinor: $closing,
            obligations: $periodObligations,
            openingOverpaidMinor: $openingOverpaid,
            closingOverpaidMinor: $closingOverpaid,
        );
    }
}
