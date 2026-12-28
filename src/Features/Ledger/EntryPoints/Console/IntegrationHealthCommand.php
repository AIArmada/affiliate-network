<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console;

use AIArmada\AffiliateNetwork\Contracts\NotificationDispatcher;
use AIArmada\AffiliateNetwork\Data\NotificationPayload;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\IntegrationHealthQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class IntegrationHealthCommand extends Command
{
    protected $signature = 'affiliate-network:integration-health {--site= : Evaluate one site ID}';

    protected $description = 'Monitor failed integration requests and inactivity signals without treating inactivity as proof of failure';

    public function handle(IntegrationHealthQuery $query, SitesApi $sites, NotificationDispatcher $dispatcher): int
    {
        $today = CarbonImmutable::now()->toDateString();
        $threshold = max(1, (int) config('affiliate-network.health.failure_threshold', 3));
        $filter = $this->option('site');
        $signals = 0;

        foreach ($sites->listAllUnscoped() as $site) {
            if (is_string($filter) && $filter !== '' && $site->id !== $filter) {
                continue;
            }

            try {
                $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);
                $report = OwnerContext::withOwner($owner, fn (): array => $query->forSite($site->id));

                if ($report['recent_failure_count'] >= $threshold) {
                    $dispatcher->dispatchToOwner(
                        $site->ownerType,
                        $site->ownerId,
                        'integration_alert',
                        'affiliate_site',
                        $site->id,
                        'integration-failures:' . $site->id . ':' . $today,
                        new NotificationPayload('Integration request failures observed', sprintf('Merchant site %s recorded %d failed integration requests in the last 24 hours.', $site->id, $report['recent_failure_count']), ['type' => 'failed_requests', 'report' => $report]),
                    );
                    $signals++;
                }

                if ($report['inactive']) {
                    $dispatcher->dispatchToOwner(
                        $site->ownerType,
                        $site->ownerId,
                        'integration_alert',
                        'affiliate_site',
                        $site->id,
                        'integration-inactivity:' . $site->id . ':' . $today,
                        new NotificationPayload('Integration inactivity signal', sprintf('No observed successful integration activity was recorded for merchant site %s in the configured window. Inactivity alone is not proof of failure.', $site->id), ['type' => 'inactivity', 'report' => $report]),
                    );
                    $signals++;
                }
            } catch (Throwable $exception) {
                Log::warning('affiliate-network.integration_health.site_skipped', [
                    'site_id' => $site->id,
                    'message' => $exception->getMessage(),
                ]);

                continue;
            }
        }

        $this->info('Integration health notifications: ' . $signals);

        return self::SUCCESS;
    }
}
