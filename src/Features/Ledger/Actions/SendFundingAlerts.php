<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\NotificationDispatcher;
use AIArmada\AffiliateNetwork\Data\NotificationPayload;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\MerchantFundingSummaryQuery;
use Carbon\CarbonImmutable;

final readonly class SendFundingAlerts
{
    public function __construct(
        private MerchantFundingSummaryQuery $summaries,
        private NotificationDispatcher $dispatcher,
    ) {}

    public function execute(): int
    {
        $today = CarbonImmutable::now()->toDateString();
        $threshold = (int) config('affiliate-network.funding.low_balance_threshold_minor', 0);
        $sent = 0;

        foreach ($this->summaries->execute() as $summary) {
            if ($summary['prepaid_balance_minor'] !== null && $summary['prepaid_balance_minor'] <= $threshold) {
                $this->dispatcher->dispatchToOwner(
                    $summary['owner_type'],
                    $summary['owner_id'],
                    'funding_alert',
                    'affiliate_site',
                    $summary['site_id'],
                    'low-funding:' . $summary['site_id'] . ':' . $summary['currency'] . ':' . $today,
                    new NotificationPayload('Low merchant funding', sprintf('Merchant site %s funding in %s is below the configured threshold.', $summary['site_id'], $summary['currency']), ['type' => 'low_funding', 'summary' => $summary]),
                );
                $sent++;
            }

            if ($summary['overdue_minor'] > 0) {
                $this->dispatcher->dispatchToOwner(
                    $summary['owner_type'],
                    $summary['owner_id'],
                    'funding_alert',
                    'affiliate_site',
                    $summary['site_id'],
                    'overdue:' . $summary['site_id'] . ':' . $summary['currency'] . ':' . $today,
                    new NotificationPayload('Merchant settlement overdue', sprintf('Merchant site %s has overdue settlement receivables in %s.', $summary['site_id'], $summary['currency']), ['type' => 'overdue', 'summary' => $summary]),
                );
                $sent++;
            }
        }

        return $sent;
    }
}
