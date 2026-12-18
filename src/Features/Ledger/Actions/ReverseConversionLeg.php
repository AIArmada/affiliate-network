<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedCorrection;
use AIArmada\AffiliateNetwork\Events\ConversionReversed;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingReservation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

final class ReverseConversionLeg
{
    public function __construct(
        private readonly SitesApi $sites,
        private readonly AttributionApi $attribution,
        private readonly ResolveLegOwnerQuery $owners,
        private readonly ?NetworkLedger $ledger = null,
        private readonly ?PostbacksApi $postbacks = null,
    ) {}

    public function execute(string $legId, string $reason, ?VerifiedManagedCorrection $sourceCorrection = null, bool $remote = false, ?string $authorizedSiteId = null, bool $dryRun = false): NetworkConversionLeg
    {
        $preview = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereKey($legId)
            ->firstOrFail();

        $owner = $this->owners->forLeg($preview);

        return OwnerContext::withOwner($owner, fn (): NetworkConversionLeg => $this->reverse($preview, $legId, $reason, $sourceCorrection, $remote, $authorizedSiteId, $dryRun));
    }

    private function reverse(NetworkConversionLeg $preview, string $legId, string $reason, ?VerifiedManagedCorrection $sourceCorrection, bool $remote, ?string $authorizedSiteId, bool $dryRun): NetworkConversionLeg
    {
        $verification = app(VerifyExternalServiceOutcome::class);
        $proof = null;

        if ($preview->managed_program_id === null && ExternalServiceSubject::applies($preview->event_type)) {
            if ($authorizedSiteId !== null && $preview->site_id !== $authorizedSiteId) {
                throw new InvalidArgumentException('Reversal is outside the authorized merchant site.');
            }

            if ($preview->parent_leg_id === null && in_array($preview->status, [LegStatus::Pending, LegStatus::Posted], true)) {
                $adjustments = NetworkConversionLeg::query()->withoutGlobalScopes()->where('parent_leg_id', $preview->getKey())
                    ->whereIn('status', [LegStatus::Pending, LegStatus::Posted])->get();
                $netRevenue = (int) $preview->revenue_minor + (int) $adjustments->sum('revenue_minor');
                $netCommission = (int) $preview->commission_minor + (int) $adjustments->sum('commission_minor');
                $subject = $verification->correctionSubject($preview, 'reverse', 'void', $netRevenue, 0, $netCommission, 0, null);
                $proof = $subject === null ? null : $verification->acquire($subject);
            }
        }

        [$reversal, $original] = (new NetworkConversionLeg)->getConnection()->transaction(function () use ($legId, $reason, $sourceCorrection, $remote, $authorizedSiteId, $verification, $proof): array {
            $locked = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($legId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($authorizedSiteId !== null && $locked->site_id !== $authorizedSiteId) {
                throw new InvalidArgumentException('Reversal is outside the authorized merchant site.');
            }

            if ($locked->parent_leg_id !== null && $locked->status === LegStatus::Reversed) {
                return [$locked, $locked];
            }

            if ($locked->status === LegStatus::Reversed) {
                $companion = $this->findCompanion($locked);

                if ((($remote || $locked->source_event_key !== null) && $locked->managed_program_id !== null && ! isset($companion->metadata['source_correction_evidence']))
                    || ($sourceCorrection !== null && $companion->source_event_key !== $sourceCorrection->key())) {
                    throw new InvalidArgumentException('Reversal does not match verified source correction.');
                }

                $sourceCorrection?->assertReplay($locked->toSnapshot(), 'void', 'reverse', $companion->metadata['source_correction_evidence'] ?? null);

                return [$companion, $locked];
            }

            if ($locked->parent_leg_id !== null) {
                throw new InvalidArgumentException('Reverse the original conversion, not its adjustment.');
            }

            if (in_array($locked->status, [LegStatus::Provisional, LegStatus::Superseded], true)) {
                throw new InvalidArgumentException('Only pending or posted conversions can be reversed.');
            }

            $adjustments = NetworkConversionLeg::query()->withoutGlobalScopes()
                ->where('parent_leg_id', $locked->getKey())
                ->whereIn('status', [LegStatus::Pending, LegStatus::Posted])
                ->lockForUpdate()->get();

            $netRevenue = (int) $locked->revenue_minor + (int) $adjustments->sum('revenue_minor');
            $netCommission = (int) $locked->commission_minor + (int) $adjustments->sum('commission_minor');
            $netFee = (int) $locked->fee_minor + (int) $adjustments->sum('fee_minor');
            $netPayout = $netCommission - $netFee;

            if (($remote || $locked->source_event_key !== null) && $locked->managed_program_id !== null && $sourceCorrection === null) {
                throw new InvalidArgumentException('Managed remote reversal requires verified source correction.');
            }

            if ($sourceCorrection !== null) {
                $sourceCorrection->assertMatches($locked->toSnapshot(), 'void', 'reverse', $netRevenue, 0);
                app(ProgramAttributionAuthority::class)->assertManagedCorrectionClaim($sourceCorrection, spl_object_id($locked->getConnection()));

                if (NetworkConversionLeg::query()->withoutGlobalScopes()->where('source_event_key', $sourceCorrection->key())->exists()) {
                    throw new InvalidArgumentException('Source correction is already bound to a commercial event.');
                }
            }

            $subject = $verification->correctionSubject($locked, 'reverse', 'void', $netRevenue, 0, $netCommission, 0, null);
            $externalService = $subject === null ? null : $verification->accept($subject, $proof);
            $statementCredit = null;

            foreach ([$locked, ...$adjustments] as $source) {
                if (! $source->statement_recognized && $source->statement_id === null) {
                    continue;
                }

                $statementCredit ??= ['revenue' => 0, 'commission' => 0, 'fee' => 0, 'payout' => 0];
                $statementCredit['revenue'] -= $source->revenue_minor;
                $statementCredit['commission'] -= $source->commission_minor;
                $statementCredit['fee'] -= $source->fee_minor;
                $statementCredit['payout'] -= $source->payout_minor;
                $source->statement_recognized = true;
            }

            foreach ($adjustments as $adjustment) {
                if (! $adjustment->forceFill(['status' => LegStatus::Reversed])->save()) {
                    throw new RuntimeException('Conversion adjustment reversal was cancelled.');
                }
            }

            if (! $locked->forceFill(['status' => LegStatus::Reversed])->save()) {
                throw new RuntimeException('Conversion reversal was cancelled.');
            }

            $companion = NetworkConversionLeg::create([
                'link_id' => $locked->link_id,
                'canonical_tracking_link_id' => $locked->canonical_tracking_link_id,
                'verified_click_id' => $locked->verified_click_id,
                'verified_clicked_at' => $locked->verified_clicked_at,
                'canonical_promotion_code_id' => $locked->canonical_promotion_code_id,
                'offer_id' => $locked->offer_id,
                'managed_program_id' => $locked->managed_program_id,
                'participation_grant_id' => $locked->participation_grant_id,
                'participation_accepted_at' => $locked->participation_accepted_at,
                'payout_operator' => $locked->payout_operator,
                'site_id' => $locked->site_id,
                'affiliate_id' => $locked->affiliate_id,
                'link_code' => $locked->link_code,
                'idempotency_key' => 'rev:' . $locked->getKey(),
                'parent_leg_id' => $locked->getKey(),
                'source_event_key' => $sourceCorrection?->key(),
                'external_service_evidence_key' => $externalService?->key(),
                'revenue_minor' => 0,
                'revenue_currency' => $locked->revenue_currency,
                'commission_minor' => -$netCommission,
                'commission_currency' => $locked->commission_currency,
                'fee_minor' => -$netFee,
                'fee_bp' => $locked->fee_bp,
                'payout_minor' => -$netPayout,
                'statement_credit_revenue_minor' => $statementCredit['revenue'] ?? null,
                'statement_credit_commission_minor' => $statementCredit['commission'] ?? null,
                'statement_credit_fee_minor' => $statementCredit['fee'] ?? null,
                'statement_credit_payout_minor' => $statementCredit['payout'] ?? null,
                'tier_rate_bp' => $locked->tier_rate_bp,
                'tier_min_volume_minor' => $locked->tier_min_volume_minor,
                'external_reference' => $locked->external_reference,
                'event_type' => $locked->event_type,
                'status' => LegStatus::Reversed,
                'coupon_code' => $locked->coupon_code,
                'sub_id' => $locked->sub_id,
                'sub_id_2' => $locked->sub_id_2,
                'sub_id_3' => $locked->sub_id_3,
                'metadata' => ['reverses_id' => (string) $locked->getKey(), 'reversal_reason' => $reason, 'source_correction_evidence' => $sourceCorrection?->toArray(), 'external_service_evidence' => $externalService?->audit()],
                'occurred_at' => $sourceCorrection?->occurredAt->startOfSecond() ?? $externalService?->occurredAt->startOfSecond() ?? CarbonImmutable::now(),
            ]);

            if (! $companion->exists) {
                throw new RuntimeException('Conversion reversal companion creation was cancelled.');
            }

            if ($locked->link_id !== null) {
                $this->attribution->recordLinkCounters((string) $locked->link_id, -$netRevenue, -1);
            }

            $site = $locked->site_id === null ? null : $this->sites->lockSiteUnscoped($locked->site_id, spl_object_id($locked->getConnection()));

            if ($site !== null) {
                $funding = app(ReserveConversionFunding::class);

                if ((int) $locked->commission_minor > 0 && MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $locked->getKey())->exists()) {
                    $funding->release((string) $locked->getKey(), $site->id, $locked->commission_currency, (int) $locked->commission_minor, CarbonImmutable::now(), spl_object_id($locked->getConnection()));
                }

                foreach ($adjustments->sortByDesc('commission_minor') as $adjustment) {
                    if ((int) $adjustment->commission_minor !== 0) {
                        $funding->releaseAdjustment((string) $adjustment->getKey(), $site->id, $locked->commission_currency, (int) $adjustment->commission_minor, CarbonImmutable::now(), spl_object_id($locked->getConnection()));
                    }
                }
            }

            $this->voidLedgerPosting($locked, $reason);

            return [$companion, $locked];
        }, attempts: 3);

        if ($reversal->wasRecentlyCreated && ! $dryRun) {
            event(new ConversionReversed($original->toSnapshot(), $reversal->toSnapshot(), $reason));
        } elseif (! $dryRun) {
            $postbacks = $this->postbacks ?? (app()->bound(PostbacksApi::class) ? app(PostbacksApi::class) : null);
            $postbacks?->enqueueForLeg($reversal->toSnapshot(), PostbackEventType::ConversionReversed);
        }

        return $reversal;
    }

    private function findCompanion(NetworkConversionLeg $leg): NetworkConversionLeg
    {
        return NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('idempotency_key', 'rev:' . $leg->getKey())
            ->firstOrFail();
    }

    private function voidLedgerPosting(NetworkConversionLeg $leg, string $reason): void
    {
        if ($leg->payout_operator !== PayoutOperator::AffiliateLedger) {
            return;
        }

        $ledger = $this->ledger ?? throw AffiliatesNotInstalled::forFeature('selected payout operator');

        $siteId = $leg->site_id ?? throw new InvalidArgumentException('A commercial event requires a merchant site.');

        $posted = $ledger->voidPosting($siteId, $leg->external_reference, $reason, $leg->event_type);

        if ($leg->fulfilled_at !== null) {
            $receipt = $leg->metadata['fulfilled'] ?? null;

            if ($posted === null || ! is_array($receipt) || ($receipt['reference'] ?? null) !== $posted->id
                || $posted->commissionMinor !== $leg->payout_minor || $posted->commissionCurrency !== $leg->commission_currency
                || ! in_array($posted->status, ['rejected', 'reversed'], true)) {
                throw new RuntimeException('Merchant ledger failed to reverse the fulfilled conversion.');
            }
        }
    }
}
