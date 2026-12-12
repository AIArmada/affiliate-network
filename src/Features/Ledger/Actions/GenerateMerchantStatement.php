<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;

final class GenerateMerchantStatement
{
    public function __construct(
        private readonly SitesApi $sites,
    ) {}

    public function execute(string $siteId, string $currency, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): MerchantStatement
    {
        $connection = (new NetworkConversionLeg)->getConnection();

        if ($connection !== (new MerchantStatement)->getConnection()) {
            throw new LogicException('Merchant statement operations require a shared database connection.');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $connection->transaction(function () use ($connection, $siteId, $currency, $periodStart, $periodEnd): MerchantStatement {
                    $site = $this->sites->lockSiteUnscoped($siteId, spl_object_id($connection));

                    if ($site === null) {
                        throw new InvalidArgumentException('Merchant statement site does not exist.');
                    }

                    if (OwnerScopeConfigFactory::fromConfig('affiliate-network.owner')->enabled) {
                        $owner = OwnerContext::resolve();
                        OwnerContext::assertResolvedOrExplicitGlobal($owner);

                        if ($site->ownerType !== $owner?->getMorphClass()
                            || ($site->ownerId === null ? null : (string) $site->ownerId) !== ($owner === null ? null : (string) $owner->getKey())) {
                            throw new AuthorizationException('Merchant statement site belongs to a different owner.');
                        }
                    }

                    $currency = mb_strtoupper($currency);
                    $statement = MerchantStatement::create([
                        'owner_type' => $site->ownerType,
                        'owner_id' => $site->ownerId,
                        'site_id' => $siteId,
                        'statement_number' => $this->statementNumber($siteId, $periodEnd),
                        'status' => SettlementStatus::Draft,
                        'currency' => $currency,
                        'period_start' => $periodStart,
                        'period_end' => $periodEnd,
                        'leg_count' => 0,
                        'gross_revenue_minor' => 0,
                        'commission_minor' => 0,
                        'fee_minor' => 0,
                        'payout_minor' => 0,
                    ]);

                    $query = NetworkConversionLeg::query()
                        ->withoutGlobalScopes()
                        ->where('site_id', $siteId)
                        ->where('commission_currency', $currency)
                        ->where('status', LegStatus::Posted)
                        ->whereNull('statement_id')
                        ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
                        ->whereBetween('occurred_at', [$periodStart, $periodEnd]);

                    do {
                        $ids = (clone $query)->orderBy('id')->limit(1000)->lockForUpdate()->pluck('id');

                        if ($ids->isNotEmpty()) {
                            (clone $query)->whereIn('id', $ids->all())->update(['statement_id' => $statement->getKey()]);
                        }
                    } while ($ids->count() === 1000);

                    $totals = NetworkConversionLeg::query()
                        ->withoutGlobalScopes()
                        ->where('statement_id', $statement->getKey())
                        ->toBase()
                        ->selectRaw('COUNT(CASE WHEN parent_leg_id IS NULL THEN 1 END) AS leg_count')
                        ->selectRaw('COALESCE(SUM(revenue_minor), 0) AS gross_revenue_minor')
                        ->selectRaw('COALESCE(SUM(commission_minor), 0) AS commission_minor')
                        ->selectRaw('COALESCE(SUM(fee_minor), 0) AS fee_minor')
                        ->selectRaw('COALESCE(SUM(payout_minor), 0) AS payout_minor')
                        ->first();

                    $statement->forceFill([
                        'leg_count' => (int) ($totals->leg_count ?? 0),
                        'gross_revenue_minor' => (int) ($totals->gross_revenue_minor ?? 0),
                        'commission_minor' => (int) ($totals->commission_minor ?? 0),
                        'fee_minor' => (int) ($totals->fee_minor ?? 0),
                        'payout_minor' => (int) ($totals->payout_minor ?? 0),
                    ])->save();

                    return $statement->refresh();
                });
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }
    }

    private function statementNumber(string $siteId, CarbonImmutable $periodEnd): string
    {
        $base = sprintf('MS-%s-%s', mb_substr($siteId, 0, 8), $periodEnd->format('Ym'));
        $candidate = $base;
        $suffix = 1;

        $used = MerchantStatement::query()
            ->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('statement_number', $base)->orWhere('statement_number', 'like', $base . '-%'))
            ->pluck('statement_number')
            ->flip();

        while ($used->has($candidate)) {
            $suffix++;
            $candidate = $base . '-' . $suffix;
        }

        return $candidate;
    }
}
