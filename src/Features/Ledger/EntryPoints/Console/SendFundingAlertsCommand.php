<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console;

use AIArmada\AffiliateNetwork\Features\Ledger\Actions\SendFundingAlerts;
use Illuminate\Console\Command;

final class SendFundingAlertsCommand extends Command
{
    protected $signature = 'affiliate-network:funding-alerts';

    protected $description = 'Notify owners about low merchant funding and overdue settlement statements';

    public function handle(SendFundingAlerts $alerts): int
    {
        $this->info('Funding alerts sent: ' . $alerts->execute());

        return self::SUCCESS;
    }
}
