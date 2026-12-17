<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\FulfillmentResult;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use LogicException;
use RuntimeException;

final class FulfillConversionLeg
{
    public function __construct(
        private readonly Fulfillment $fulfillment,
        private readonly SitesApi $sites,
        private readonly ResolveLegOwnerQuery $owners,
        private readonly PropagateLedgerAdjustment $propagation,
        private readonly ReserveConversionFunding $funding,
    ) {}

    public function execute(string $legId, ?string $reference = null): NetworkConversionLeg
    {
        $preview = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereKey($legId)
            ->firstOrFail();

        return OwnerContext::withOwner($this->owners->forLeg($preview), function () use ($preview, $legId, $reference): NetworkConversionLeg {
            if ($preview->adjustment_sequence !== null && $preview->parent_leg_id !== null && $this->propagation->available($preview->payout_operator)) {
                $this->fulfill($preview->parent_leg_id, $reference, deferIfIneligible: true);

                return $preview->refresh();
            }

            return $this->fulfill($legId, $reference);
        });
    }

    private function fulfill(string $legId, ?string $reference, bool $deferIfIneligible = false): NetworkConversionLeg
    {
        return (new NetworkConversionLeg)->getConnection()->transaction(function () use ($legId, $reference, $deferIfIneligible): NetworkConversionLeg {
            $leg = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($legId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($deferIfIneligible && ($leg->status !== LegStatus::Posted || ($leg->fulfilled_at === null && ! $this->settlementAllows($leg)))) {
                return $leg;
            }

            if ($leg->fulfilled_at !== null) {
                $this->fulfillAdjustments($leg);

                return $leg;
            }

            if ($leg->status !== LegStatus::Posted) {
                throw new RuntimeException('Only posted legs can be fulfilled.');
            }

            $this->assertPayWhenPaidGate($leg);

            $result = $this->fulfillment->fulfill($leg->toSnapshot(), $reference);

            $this->persistOutcome($leg, $result);

            if ($leg->fulfilled_at !== null) {
                $this->funding->consume((string) $leg->getKey(), spl_object_id($leg->getConnection()));
                $this->fulfillAdjustments($leg);
            }

            return $leg->refresh();
        }, attempts: 3);
    }

    private function fulfillAdjustments(NetworkConversionLeg $root): void
    {
        if (! $this->propagation->available($root->payout_operator) || $root->parent_leg_id !== null || $root->status !== LegStatus::Posted) {
            return;
        }

        $adjustments = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->where('parent_leg_id', $root->getKey())
            ->where('status', LegStatus::Posted)
            ->whereNull('fulfilled_at')
            ->whereNotNull('adjustment_sequence')
            ->orderBy('adjustment_sequence')
            ->lockForUpdate()->get();

        foreach ($adjustments as $adjustment) {
            $this->propagation->execute($root, $adjustment);
        }
    }

    private function assertPayWhenPaidGate(NetworkConversionLeg $leg): void
    {
        if (! $this->settlementAllows($leg)) {
            throw new RuntimeException('Pay-when-paid: conversion leg cannot be fulfilled until its merchant statement is paid.');
        }
    }

    private function settlementAllows(NetworkConversionLeg $leg): bool
    {
        $connection = $leg->getConnection();

        if ((new MerchantStatement)->getConnection() !== $connection) {
            throw new LogicException('Conversion settlement requires a shared database connection.');
        }

        $site = $leg->site_id === null ? null : $this->sites->lockSiteUnscoped($leg->site_id, spl_object_id($connection));

        if ($site === null || ! $site->isVerified()) {
            return false;
        }

        if (! $site->requireSettledForPayout) {
            return true;
        }

        $statement = $leg->statement_id === null
            ? null
            : MerchantStatement::query()->withoutGlobalScopes()->whereKey($leg->statement_id)->sharedLock()->first();

        return $statement instanceof MerchantStatement && $statement->site_id === $leg->site_id
            && $statement->currency === $leg->commission_currency && $statement->hasConfirmedPayment();
    }

    private function persistOutcome(NetworkConversionLeg $leg, FulfillmentResult $result): void
    {
        $metadata = $leg->metadata ?? [];
        unset($metadata['fulfilled'], $metadata['unfulfillable'], $metadata['reconciliation_required']);

        if ($result->receipt !== null) {
            if ($result->receipt->adapter !== $leg->payout_operator->value || $result->receipt->legId !== (string) $leg->getKey()) {
                throw new RuntimeException('Fulfillment receipt does not match the selected payout operator and leg.');
            }

            $metadata['fulfilled'] = $result->receipt->toArray();

            if (! $leg->forceFill([
                'fulfilled_at' => $result->receipt->fulfilledAt,
                'metadata' => $metadata,
            ])->save()) {
                throw new RuntimeException('Conversion leg fulfillment receipt persistence was cancelled.');
            }

            return;
        }

        $reason = $result->unfulfillableReason ?? 'unknown';

        if ($reason === 'reconciliation_required') {
            $metadata['reconciliation_required'] = true;
        } else {
            $metadata['unfulfillable'] = $reason;
        }

        if (! $leg->forceFill(['metadata' => $metadata])->save()) {
            throw new RuntimeException('Conversion leg fulfillment outcome persistence was cancelled.');
        }
    }
}
