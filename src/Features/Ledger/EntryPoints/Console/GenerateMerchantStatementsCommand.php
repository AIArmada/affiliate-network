<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console;

use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class GenerateMerchantStatementsCommand extends Command
{
    protected $signature = 'affiliate-network:generate-statements
                            {--period-start= : Optional earliest occurrence (defaults to all unbilled prior periods)}
                            {--period-end= : Period end (defaults to the end of the previous month or selected start month)}
                            {--issue : Issue draft statements immediately}';

    protected $description = 'Generate merchant statements from posted conversion legs';

    public function handle(GenerateMerchantStatement $generate, IssueMerchantStatement $issue): int
    {
        $siteModel = config('affiliate-network.models.site');

        if (! is_string($siteModel) || ! class_exists($siteModel) || ! is_subclass_of($siteModel, Model::class)) {
            $this->error('Affiliate site model is not configured.');

            return self::FAILURE;
        }

        $periodStart = $this->resolveDate('period-start');
        $periodEnd = $this->resolveDate('period-end') ?? ($periodStart ?? CarbonImmutable::now()->subMonthNoOverflow())->endOfMonth();

        if ($periodStart !== null && $periodStart->gt($periodEnd)) {
            $this->error('Statement period start must not be after the period end.');

            return self::FAILURE;
        }

        $leg = new NetworkConversionLeg;
        $site = new $siteModel;
        if ($leg->getConnection() !== $site->getConnection()) {
            $this->error('Merchant statement generation requires a shared database connection.');

            return self::FAILURE;
        }

        $groups = $leg->getConnection()->query()->fromSub(NetworkConversionLeg::query()->withoutGlobalScopes()->billable()->toBase(), 'legs')
            ->join($site->getTable() . ' as sites', 'sites.id', '=', 'legs.site_id')
            ->whereNull('legs.statement_id')
            ->where('legs.occurred_at', '<=', $periodEnd)
            ->select(['legs.site_id', 'legs.commission_currency', 'sites.owner_type', 'sites.owner_id'])
            ->selectRaw('MIN(legs.occurred_at) AS first_occurrence')
            ->groupBy('legs.site_id', 'legs.commission_currency', 'sites.owner_type', 'sites.owner_id')
            ->orderBy('legs.site_id')
            ->orderBy('legs.commission_currency');

        if ($periodStart !== null) {
            $groups->where('legs.occurred_at', '>=', $periodStart);
        }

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
                $statementStart = $periodStart ?? CarbonImmutable::parse((string) $group->first_occurrence)
                    ->setTimezone($periodEnd->getTimezone())->startOfMonth();

                $run = function () use ($generate, $issue, $lastSiteId, $lastCurrency, $statementStart, $periodEnd): void {
                    $statement = $generate->execute($lastSiteId, $lastCurrency, $statementStart, $periodEnd);

                    if ((bool) $this->option('issue')) {
                        $issue->execute((string) $statement->getKey());
                    }
                };

                try {
                    if ($ownerEnabled) {
                        $owners[$key] ??= OwnerContext::fromTypeAndIdOrFail($group->owner_type, $group->owner_id);
                        OwnerContext::withOwner($owners[$key], $run);
                    } else {
                        $run();
                    }

                    $created++;
                } catch (InvalidArgumentException | ModelNotFoundException $exception) {
                    Log::warning('affiliate-network.statements.skipped', [
                        'site_id' => $lastSiteId,
                        'currency' => $lastCurrency,
                        'message' => $exception->getMessage(),
                    ]);

                    continue;
                }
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
