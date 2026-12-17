<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\FulfillmentReceipt;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class PropagateLedgerAdjustment
{
    public function __construct(private SitesApi $sites, private ?NetworkLedger $ledger = null) {}

    public function available(PayoutOperator $operator): bool
    {
        if ($operator === PayoutOperator::HostManual) {
            return false;
        }

        if ($this->ledger === null) {
            throw AffiliatesNotInstalled::forFeature('selected payout operator');
        }

        return true;
    }

    /**
     * Caller holds the root lock and runs in its owner context and
     * transaction. Never fulfill an adjustment as an independent sale.
     */
    public function execute(NetworkConversionLeg $root, NetworkConversionLeg $adjustment): void
    {
        if (! $this->available($root->payout_operator) || $adjustment->fulfilled_at !== null) {
            return;
        }

        if ($root->fulfilled_at === null || $root->status !== LegStatus::Posted
            || $adjustment->payout_operator !== $root->payout_operator
            || $adjustment->parent_leg_id !== (string) $root->getKey()
            || $adjustment->status !== LegStatus::Posted) {
            throw new RuntimeException('Adjustment fulfillment requires its fulfilled posted root.');
        }

        if ($adjustment->payout_minor > 0) {
            $site = $root->site_id === null ? null : $this->sites->lockSiteUnscoped($root->site_id, spl_object_id($root->getConnection()));

            if ($site === null || ! $site->isVerified()) {
                return;
            }

            if ($site->requireSettledForPayout) {
                $statement = $adjustment->statement_id === null ? null : MerchantStatement::query()->withoutGlobalScopes()
                    ->whereKey($adjustment->statement_id)->where('site_id', $root->site_id)
                    ->where('currency', $adjustment->commission_currency)->sharedLock()->first();

                if ($statement === null || ! $statement->hasConfirmedPayment()) {
                    return;
                }
            }
        }

        if ($adjustment->revenue_minor < 0 || $adjustment->payout_minor < 0) {
            $postedAdjustments = NetworkConversionLeg::query()->withoutGlobalScopes()
                ->where('parent_leg_id', $root->getKey())->where('status', LegStatus::Posted)
                ->whereNotNull('fulfilled_at')->get(['revenue_minor', 'payout_minor']);

            if ($root->revenue_minor + (int) $postedAdjustments->sum('revenue_minor') + $adjustment->revenue_minor < 0
                || $root->payout_minor + (int) $postedAdjustments->sum('payout_minor') + $adjustment->payout_minor < 0) {
                return;
            }
        }

        $reference = $adjustment->metadata['adjustment_reference'] ?? null;
        $reason = $adjustment->metadata['adjustment_reason'] ?? null;

        if (! is_string($reference) || $reference === '' || ! is_string($reason)) {
            throw new RuntimeException('Adjustment metadata is incomplete.');
        }

        $ledger = $this->ledger ?? throw AffiliatesNotInstalled::forFeature('selected payout operator');
        $posted = $ledger->adjustPosting(
            $root->site_id ?? throw new RuntimeException('A commercial event requires a merchant site.'),
            (string) $root->external_reference,
            $reference,
            (int) $adjustment->revenue_minor,
            (int) $adjustment->payout_minor,
            $reason,
            (string) $root->event_type,
        );

        if ($posted === null || ! in_array($posted->status, ['pending', 'qualified', 'approved', 'paid'], true)
            || $posted->commissionMinor !== (int) $adjustment->payout_minor
            || mb_strtoupper($posted->commissionCurrency) !== mb_strtoupper((string) $adjustment->commission_currency)) {
            throw new RuntimeException('Merchant ledger failed to post the exact adjustment.');
        }

        $receipt = new FulfillmentReceipt(
            legId: (string) $adjustment->getKey(),
            adapter: 'affiliate-ledger',
            reference: $posted->id,
            fulfilledAt: CarbonImmutable::now(),
        );

        $metadata = $adjustment->metadata ?? [];
        $metadata['fulfilled'] = $receipt->toArray();

        if (! $adjustment->forceFill([
            'fulfilled_at' => $receipt->fulfilledAt,
            'metadata' => $metadata,
        ])->save()) {
            throw new RuntimeException('Adjustment fulfillment receipt persistence was cancelled.');
        }

        if ($adjustment->commission_minor > 0) {
            app(ReserveConversionFunding::class)->consume((string) $adjustment->getKey(), spl_object_id($adjustment->getConnection()));
        }
    }
}
