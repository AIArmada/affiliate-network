<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\FulfillmentReceipt;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class PropagateLedgerAdjustment
{
    public function __construct(private SitesApi $sites, private ?NetworkLedger $ledger = null) {}

    public function available(): bool
    {
        return $this->ledger !== null;
    }

    /**
     * Caller holds the root lock and runs in its owner context and
     * transaction. Never fulfill an adjustment as an independent sale.
     */
    public function execute(NetworkConversionLeg $root, NetworkConversionLeg $adjustment): void
    {
        if ($this->ledger === null || $adjustment->fulfilled_at !== null) {
            return;
        }

        if ($root->fulfilled_at === null || $root->status !== LegStatus::Posted
            || $adjustment->parent_leg_id !== (string) $root->getKey()
            || $adjustment->status !== LegStatus::Posted) {
            throw new RuntimeException('Adjustment fulfillment requires its fulfilled posted root.');
        }

        $site = $root->site_id === null ? null : $this->sites->findByIdUnscoped($root->site_id);

        if ($site?->requireSettledForPayout === true && $adjustment->payout_minor > 0) {
            if ($adjustment->statement_id === null || ! MerchantStatement::query()->withoutGlobalScopes()
                ->whereKey($adjustment->statement_id)->where('site_id', $root->site_id)
                ->where('status', SettlementStatus::Paid)->exists()) {
                return;
            }
        }

        // An unpaid positive correction may precede a refund. Do not
        // overdraw the posted merchant root; retry when that correction settles.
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

        $posted = $this->ledger->adjustPosting(
            LedgerSourceRef::forLeg($root->link_id, $root->coupon_code, (string) $root->offer_id, $root->site_id),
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
            adapter: 'engine-payouts',
            reference: $posted->id,
            fulfilledAt: CarbonImmutable::now(),
        );

        $metadata = $adjustment->metadata ?? [];
        $metadata['fulfilled'] = $receipt->toArray();

        $adjustment->forceFill([
            'fulfilled_at' => $receipt->fulfilledAt,
            'metadata' => $metadata,
        ])->save();
    }
}
