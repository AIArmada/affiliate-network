<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingMovement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingReservation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final readonly class ReserveConversionFunding
{
    public function __construct(
        private CatalogApi $catalog,
        private SitesApi $sites,
        private CheckOfferCaps $caps,
    ) {}

    public function execute(string $offerId, string $affiliateId, string $siteId, int $commissionMinor, int $payoutMinor, string $commissionCurrency, CarbonImmutable $occurredAt, int $connectionIdentity, ?string $legId = null): void
    {
        $offer = $this->catalog->lockOfferUnscoped($offerId, $connectionIdentity);
        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($offer === null || $offer->siteId !== $siteId || $site === null || ! $site->isVerified()) {
            throw new InvalidArgumentException('Commercial funding requires a verified merchant site and matching offer.');
        }

        if ($commissionMinor !== 0 && $site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $commissionCurrency) {
            throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
        }

        $this->caps->check($offerId, $affiliateId, $payoutMinor, $occurredAt, $commissionMinor);

        if ($commissionMinor === 0) {
            return;
        }

        if ($address = $this->newCommitmentBlockReason($siteId, $site)) {
            throw CapExceededException::forOffer($offerId, $address);
        }

        $existing = $legId === null ? null : MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $legId)->first();

        if ($existing !== null) {
            return;
        }

        $reference = 'reserve:' . ($legId ?? 'unlinked') . ':' . $occurredAt->toIso8601String();

        if ($site->prepaidBalanceMinor === null) {
            if ($site->exposureLimitMinor !== null) {
                $open = $this->openExposureMinor($siteId, $commissionCurrency);

                if ($open + $commissionMinor > $site->exposureLimitMinor) {
                    throw CapExceededException::forOffer($offerId, 'merchant_exposure_limit');
                }
            }

            $this->createReservation($siteId, $legId, $commissionCurrency, $commissionMinor, $reference, $occurredAt, 0);

            return;
        }

        if ($site->prepaidBalanceMinor < $commissionMinor) {
            throw CapExceededException::forOffer($offerId, 'site_prepaid_balance');
        }

        $balance = $this->sites->adjustPrepaidBalance($siteId, -$commissionMinor);
        $this->createReservation($siteId, $legId, $commissionCurrency, $commissionMinor, $reference, $occurredAt, $commissionMinor);
        $this->recordMovement($siteId, $commissionCurrency, 'reservation', -$commissionMinor, $balance, $legId, $reference, $occurredAt);
    }

    public function adjust(string $offerId, string $siteId, int $commissionDelta, int $payoutDelta, string $commissionCurrency, CarbonImmutable $at, int $connectionIdentity, string $rootLegId, ?string $reference = null, ?string $legId = null): void
    {
        $offer = $this->catalog->lockOfferUnscoped($offerId, $connectionIdentity);
        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($offer === null || $offer->siteId !== $siteId || $site === null) {
            throw new InvalidArgumentException('Commercial adjustment requires an existing merchant site and matching offer.');
        }

        if ($commissionDelta > 0 && $site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $commissionCurrency) {
            throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
        }

        if ($commissionDelta > 0 || $payoutDelta > 0) {
            if (! $site->isVerified()) {
                throw new InvalidArgumentException('Increasing a commercial obligation requires a verified merchant site.');
            }

            $this->caps->check($offerId, proposedPayoutMinor: $payoutDelta, at: $at, proposedCommissionMinor: $commissionDelta, adjustment: true);

            if ($site->prepaidBalanceMinor === null && $site->exposureLimitMinor !== null && $commissionDelta > 0) {
                $open = $this->openExposureMinor($siteId, $commissionCurrency);

                if ($open + $commissionDelta > $site->exposureLimitMinor) {
                    throw CapExceededException::forOffer($offerId, 'merchant_exposure_limit');
                }
            }
        }

        if ($commissionDelta === 0) {
            return;
        }

        if ($commissionDelta < 0) {
            if ($legId === null) {
                throw new LogicException('Funding adjustment requires a canonical leg identity.');
            }

            $credit = $this->refundableFundingMinor($rootLegId, $siteId, $offerId, $commissionCurrency, $commissionDelta);

            if ($credit > 0) {
                if ($site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $commissionCurrency) {
                    throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
                }

                $balance = $this->sites->adjustPrepaidBalance($siteId, $credit);
                $this->recordMovement($siteId, $commissionCurrency, 'adjustment', $credit, $balance, $legId, $reference, $at);
            }

            return;
        }

        if ($site->prepaidBalanceMinor === null) {
            if ($legId !== null) {
                $this->createReservation($siteId, $legId, $commissionCurrency, $commissionDelta, $reference ?? ('adjust:' . $legId), $at, 0);
            }

            return;
        }

        if ($commissionDelta > $site->prepaidBalanceMinor) {
            throw CapExceededException::forOffer($offerId, 'site_prepaid_balance');
        }

        $balance = $this->sites->adjustPrepaidBalance($siteId, -$commissionDelta);
        $this->recordMovement($siteId, $commissionCurrency, 'adjustment', -$commissionDelta, $balance, $legId, $reference, $at);

        if ($legId !== null) {
            $this->createReservation($siteId, $legId, $commissionCurrency, $commissionDelta, $reference ?? ('adjust:' . $legId), $at, $commissionDelta);
        }
    }

    private function refundableFundingMinor(string $rootLegId, string $siteId, string $offerId, string $currency, int $commissionDelta): int
    {
        $legs = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)
            ->where('offer_id', $offerId)
            ->where('commission_currency', $currency)
            ->whereIn('status', [LegStatus::Pending->value, LegStatus::Posted->value])
            ->where(static fn ($query) => $query->whereKey($rootLegId)->orWhere('parent_leg_id', $rootLegId))
            ->lockForUpdate()
            ->get(['id', 'parent_leg_id', 'commission_minor']);

        if (! $legs->contains(static fn (NetworkConversionLeg $leg): bool => (string) $leg->getKey() === $rootLegId && $leg->parent_leg_id === null)) {
            throw new InvalidArgumentException('Funding adjustment requires the original active obligation.');
        }

        $ids = $legs->modelKeys();
        $funded = (int) MerchantFundingReservation::query()->withoutOwnerScope()
            ->where('site_id', $siteId)
            ->where('currency', $currency)
            ->whereIn('leg_id', $ids)
            ->whereIn('status', ['reserved', 'consumed'])
            ->sum('funded_minor');
        $credited = (int) MerchantFundingMovement::query()->withoutOwnerScope()
            ->where('site_id', $siteId)
            ->where('currency', $currency)
            ->whereIn('leg_id', $ids)
            ->where('type', 'adjustment')
            ->where('amount_minor', '>', 0)
            ->sum('amount_minor');
        $remainingFunded = max(0, $funded - $credited);
        $targetCommission = max(0, (int) $legs->sum('commission_minor') + $commissionDelta);

        return min(abs($commissionDelta), max(0, $remainingFunded - $targetCommission));
    }

    public function consume(string $legId, int $connectionIdentity): void
    {
        $query = MerchantFundingReservation::query()->withoutOwnerScope();
        $connection = $query->getModel()->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Funding reservation consumption requires a shared active transaction.');
        }

        $reservation = $query->where('leg_id', $legId)->lockForUpdate()->first();

        if ($reservation === null || $reservation->status !== 'reserved') {
            return;
        }

        $this->withSiteOwner($reservation->site_id, function () use ($reservation, $legId): void {
            $reservation->forceFill(['status' => 'consumed', 'consumed_at' => CarbonImmutable::now()])->save();
            $site = $this->sites->findByIdUnscoped($reservation->site_id);
            $balance = $site !== null && ($site->budgetCurrency === null || mb_strtoupper($site->budgetCurrency) === $reservation->currency)
                ? $site->prepaidBalanceMinor
                : null;
            $this->recordMovement($reservation->site_id, $reservation->currency, 'consumption', 0, $balance, $legId, 'consume:' . $legId, CarbonImmutable::now());
        });
    }

    public function release(string $legId, string $siteId, string $currency, int $amountMinor, CarbonImmutable $at, int $connectionIdentity): void
    {
        $query = MerchantFundingReservation::query()->withoutOwnerScope();
        $connection = $query->getModel()->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Funding reservation release requires a shared active transaction.');
        }

        $reservation = $query->where('leg_id', $legId)->lockForUpdate()->first();

        if ($reservation === null) {
            throw new InvalidArgumentException('Funding release requires an exact existing reservation.');
        }

        if ($reservation->site_id !== $siteId || $reservation->currency !== $currency || $reservation->amount_minor !== $amountMinor) {
            throw new LogicException('Funding release reservation identity does not match the obligation.');
        }

        if ($reservation->status === 'released') {
            return;
        }

        if (! in_array($reservation->status, ['reserved', 'consumed'], true)) {
            throw new LogicException('Funding reservation status cannot be released.');
        }

        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($site === null) {
            throw new InvalidArgumentException('Funding release requires an existing merchant site.');
        }

        $fundedMinor = (int) $reservation->funded_minor;
        $currencyMatches = $site->budgetCurrency === null || mb_strtoupper($site->budgetCurrency) === $currency;
        $balance = $currencyMatches ? $site->prepaidBalanceMinor : null;

        if ($fundedMinor > 0) {
            if (! $currencyMatches) {
                throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
            }

            $balance = $this->sites->adjustPrepaidBalance($siteId, $fundedMinor);
        }

        $this->withSiteOwner($siteId, fn () => $reservation->forceFill(['status' => 'released', 'released_at' => $at])->save());
        $this->recordMovement($siteId, $currency, 'release', $fundedMinor, $balance, $legId, 'release:' . $legId, $at);
    }

    public function releaseAdjustment(string $legId, string $siteId, string $currency, int $commissionMinor, CarbonImmutable $at, int $connectionIdentity): void
    {
        if ($commissionMinor > 0) {
            $existing = MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $legId)->first();

            if ($existing !== null) {
                $this->release($legId, $siteId, $currency, $commissionMinor, $at, $connectionIdentity);

                return;
            }

            $site = $this->sites->findByIdUnscoped($siteId);

            if ($site !== null && $site->prepaidBalanceMinor === null) {
                return;
            }

            throw new InvalidArgumentException('Funding adjustment release requires an exact existing reservation.');
        }

        if ($commissionMinor === 0) {
            return;
        }

        $query = MerchantFundingReservation::query()->withoutOwnerScope();
        $connection = $query->getModel()->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Funding adjustment reversal requires a shared active transaction.');
        }

        if ($query->where('leg_id', $legId)->exists()) {
            $this->release($legId, $siteId, $currency, abs($commissionMinor), $at, $connectionIdentity);

            return;
        }

        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($site === null) {
            throw new InvalidArgumentException('Funding adjustment reversal requires an existing merchant site.');
        }

        $movements = MerchantFundingMovement::query()->withoutOwnerScope()
            ->where('site_id', $siteId)
            ->where('currency', $currency)
            ->where('leg_id', $legId);

        if ((clone $movements)->where('type', 'adjustment_reversal')->exists()) {
            return;
        }

        $credited = (int) (clone $movements)->where('type', 'adjustment')->where('amount_minor', '>', 0)->sum('amount_minor');

        if ($credited === 0) {
            return;
        }

        if ($credited > abs($commissionMinor)) {
            throw new LogicException('Funding adjustment credit exceeds the original adjustment.');
        }

        if ($site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $currency) {
            throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
        }

        $balance = $this->sites->adjustPrepaidBalance($siteId, -$credited);
        $this->recordMovement($siteId, $currency, 'adjustment_reversal', -$credited, $balance, $legId, 'release-adjustment:' . $legId, $at);
    }

    private function createReservation(string $siteId, ?string $legId, string $currency, int $amountMinor, string $reference, CarbonImmutable $at, int $fundedMinor = 0): void
    {
        $this->withSiteOwner($siteId, function () use ($siteId, $legId, $currency, $amountMinor, $reference, $at, $fundedMinor): void {
            $reservation = MerchantFundingReservation::create([
                'site_id' => $siteId,
                'leg_id' => $legId,
                'currency' => $currency,
                'amount_minor' => $amountMinor,
                'funded_minor' => $fundedMinor,
                'status' => 'reserved',
                'reference' => $reference,
                'reserved_at' => $at,
            ]);

            if (! $reservation->exists) {
                throw new LogicException('Merchant funding reservation persistence was cancelled.');
            }
        });
    }

    private function recordMovement(string $siteId, string $currency, string $type, int $amountMinor, ?int $balanceAfter, ?string $legId, ?string $reference, CarbonImmutable $at): void
    {
        $this->withSiteOwner($siteId, function () use ($siteId, $currency, $type, $amountMinor, $balanceAfter, $legId, $reference, $at): void {
            $movement = MerchantFundingMovement::create([
                'site_id' => $siteId,
                'currency' => $currency,
                'type' => $type,
                'amount_minor' => $amountMinor,
                'balance_after_minor' => $balanceAfter,
                'leg_id' => $legId,
                'reference' => $reference,
                'metadata' => null,
                'occurred_at' => $at,
            ]);

            if (! $movement->exists) {
                throw new LogicException('Merchant funding movement persistence was cancelled.');
            }
        });
    }

    /**
     * @param  list<string>  $siteIds
     * @return array<string, int>
     */
    public function openExposureMinorBySiteAndCurrency(array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }

        $totals = [];
        $add = static function (string $siteId, string $currency, int $amount) use (&$totals): void {
            $key = $siteId . '|' . $currency;
            $totals[$key] = ($totals[$key] ?? 0) + $amount;
        };

        $pending = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->whereIn('site_id', $siteIds)
            ->where('status', LegStatus::Pending->value)->whereNull('statement_id')
            ->selectRaw('site_id, commission_currency AS currency, SUM(commission_minor) AS total_minor')
            ->groupBy('site_id', 'commission_currency')
            ->get();

        foreach ($pending as $row) {
            $add((string) $row->getAttribute('site_id'), (string) $row->getAttribute('currency'), (int) $row->getAttribute('total_minor'));
        }

        $posted = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->whereIn('site_id', $siteIds)
            ->where('status', LegStatus::Posted->value)->whereNull('statement_id')
            ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
            ->selectRaw('site_id, commission_currency AS currency, SUM(COALESCE(statement_credit_commission_minor, commission_minor)) AS total_minor')
            ->groupBy('site_id', 'commission_currency')
            ->get();

        foreach ($posted as $row) {
            $add((string) $row->getAttribute('site_id'), (string) $row->getAttribute('currency'), (int) $row->getAttribute('total_minor'));
        }

        $statements = MerchantStatement::query()->withoutGlobalScopes()
            ->whereIn('site_id', $siteIds)
            ->whereIn('status', [SettlementStatus::Draft->value, SettlementStatus::Issued->value])
            ->selectRaw('site_id, currency, SUM(GREATEST(0, commission_minor - COALESCE(received_minor, 0) - COALESCE(credit_applied_minor, 0))) AS total_minor')
            ->groupBy('site_id', 'currency')
            ->get();

        foreach ($statements as $row) {
            $add((string) $row->getAttribute('site_id'), (string) $row->getAttribute('currency'), (int) $row->getAttribute('total_minor'));
        }

        $reversals = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->whereIn('site_id', $siteIds)
            ->where('status', LegStatus::Reversed->value)->whereNull('statement_id')
            ->whereNotNull('parent_leg_id')->whereNull('adjustment_sequence')
            ->selectRaw('site_id, commission_currency AS currency, SUM(statement_credit_commission_minor) AS total_minor')
            ->groupBy('site_id', 'commission_currency')
            ->get();

        foreach ($reversals as $row) {
            $add((string) $row->getAttribute('site_id'), (string) $row->getAttribute('currency'), (int) $row->getAttribute('total_minor'));
        }

        foreach ($totals as $key => $total) {
            $totals[$key] = max(0, $total);
        }

        return $totals;
    }

    public function openExposureMinor(string $siteId, string $currency): int
    {
        $pending = (int) NetworkConversionLeg::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)->where('commission_currency', $currency)
            ->where('status', LegStatus::Pending->value)->whereNull('statement_id')
            ->sum('commission_minor');

        $postedRows = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)->where('commission_currency', $currency)
            ->where('status', LegStatus::Posted->value)->whereNull('statement_id')
            ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
            ->get(['commission_minor', 'statement_credit_commission_minor']);

        $posted = 0;

        foreach ($postedRows as $row) {
            $posted += (int) ($row->statement_credit_commission_minor ?? $row->commission_minor);
        }

        $statementRows = MerchantStatement::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)->where('currency', $currency)
            ->whereIn('status', [SettlementStatus::Draft->value, SettlementStatus::Issued->value])
            ->get(['commission_minor', 'received_minor', 'credit_applied_minor']);

        $unsettled = 0;

        foreach ($statementRows as $statement) {
            $unsettled += max(0, (int) $statement->commission_minor - (int) $statement->received_minor - (int) $statement->credit_applied_minor);
        }

        $reversalCredits = (int) NetworkConversionLeg::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)->where('commission_currency', $currency)
            ->where('status', LegStatus::Reversed->value)->whereNull('statement_id')
            ->whereNotNull('parent_leg_id')->whereNull('adjustment_sequence')
            ->sum('statement_credit_commission_minor');

        return max(0, $pending + $posted + $reversalCredits + $unsettled);
    }

    private function withSiteOwner(string $siteId, callable $callback): mixed
    {
        $site = $this->sites->findByIdUnscoped($siteId);

        if ($site === null) {
            throw new InvalidArgumentException('Commercial funding requires an existing merchant site.');
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, fn () => $callback());
    }

    private function newCommitmentBlockReason(string $siteId, SiteRecord $site): ?string
    {
        if ($site->hasNewCommitmentRestriction()) {
            return 'new_commitments_blocked';
        }

        if (! (bool) config('affiliate-network.funding.block_new_commitments_when_overdue', true)) {
            return null;
        }

        $overdue = MerchantStatement::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)
            ->where('status', SettlementStatus::Issued->value)
            ->whereNotNull('due_at')
            ->where('due_at', '<', CarbonImmutable::now())
            ->whereRaw('commission_minor > received_minor + credit_applied_minor')
            ->exists();

        return $overdue ? 'merchant_overdue' : null;
    }
}
