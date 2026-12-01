<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

final class GenerateMerchantStatementsCommand extends Command
{
    protected $signature = 'affiliate-network:generate-statements
                            {--period-start= : Period start (defaults to the start of last month)}
                            {--period-end= : Period end (defaults to the end of last month)}
                            {--issue : Issue draft statements immediately}';

    protected $description = 'Generate merchant statements from posted conversion legs';

    public function handle(GenerateMerchantStatement $generate, IssueMerchantStatement $issue): int
    {
        $siteModel = config('affiliate-network.models.site');

        if (! is_string($siteModel) || ! class_exists($siteModel) || ! is_subclass_of($siteModel, Model::class)) {
            $this->error('Affiliate site model is not configured.');

            return self::FAILURE;
        }

        $periodStart = $this->resolveDate('period-start') ?? CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();
        $periodEnd = $this->resolveDate('period-end') ?? $periodStart->endOfMonth();

        $leg = new NetworkConversionLeg;
        $site = new $siteModel;
        $groups = $leg->getConnection()->table($leg->getTable() . ' as legs')
            ->join($site->getTable() . ' as sites', 'sites.id', '=', 'legs.site_id')
            ->where('legs.status', LegStatus::Posted->value)
            ->whereNull('legs.statement_id')
            ->where(static fn ($query) => $query->whereNull('legs.parent_leg_id')->orWhereNotNull('legs.adjustment_sequence'))
            ->whereBetween('legs.occurred_at', [$periodStart, $periodEnd])
            ->select(['legs.site_id', 'legs.commission_currency', 'sites.owner_type', 'sites.owner_id'])
            ->distinct()
            ->orderBy('legs.site_id')
            ->orderBy('legs.commission_currency');

        $ownerEnabled = OwnerScopeConfigFactory::fromConfig('affiliate-network.owner')->enabled;
        $currentOwner = OwnerContext::resolve();

        if ($ownerEnabled && $currentOwner !== null) {
            $groups->where('sites.owner_type', $currentOwner->getMorphClass())
                ->where('sites.owner_id', $currentOwner->getKey());
        } elseif ($ownerEnabled && OwnerContext::isExplicitGlobal()) {
            $groups->whereNull('sites.owner_type')->whereNull('sites.owner_id');
        }

        $created = 0;
        $lastSiteId = null;
        $lastCurrency = null;

        do {
            $page = clone $groups;

            if ($lastSiteId !== null) {
                $page->where(function ($query) use ($lastSiteId, $lastCurrency): void {
                    $query->where('legs.site_id', '>', $lastSiteId)
                        ->orWhere(fn ($sameSite) => $sameSite->where('legs.site_id', $lastSiteId)->where('legs.commission_currency', '>', $lastCurrency));
                });
            }

            $batch = $page->limit(500)->get();
            $owners = [];

            foreach ($batch as $group) {
                $lastSiteId = (string) $group->site_id;
                $lastCurrency = (string) $group->commission_currency;
                $key = serialize([$group->owner_type, $group->owner_id]);

                if ($ownerEnabled && ! array_key_exists($key, $owners)) {
                    $owners[$key] = OwnerContext::fromTypeAndIdOrFail($group->owner_type, $group->owner_id);
                }

                $run = function () use ($generate, $issue, $lastSiteId, $lastCurrency, $periodStart, $periodEnd): void {
                    $statement = $generate->execute($lastSiteId, $lastCurrency, $periodStart, $periodEnd);

                    if ((bool) $this->option('issue')) {
                        $issue->execute((string) $statement->getKey());
                    }
                };

                if ($ownerEnabled) {
                    OwnerContext::withOwner($owners[$key], $run);
                } else {
                    $run();
                }

                $created++;
            }
        } while ($batch->count() === 500);

        $this->info('Statements generated: ' . (int) $created);

        return self::SUCCESS;
    }

    private function resolveDate(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }
}
