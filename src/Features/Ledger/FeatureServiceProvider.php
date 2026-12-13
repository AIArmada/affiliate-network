<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger;

use AIArmada\AffiliateNetwork\Contracts\AffiliateReferenceReader;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\ConversionSignalReader;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\NotifyNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\ReverseNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\EloquentLedgerApi;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->tag([Queries\LedgerAffiliateReferences::class], AffiliateReferenceReader::class);
        $app->bind(LedgerApi::class, EloquentLedgerApi::class);
        $app->bind(ConversionSignalReader::class, EloquentLedgerApi::class);

        config([
            'affiliate-network.models.conversion_leg' => NetworkConversionLeg::class,
            'affiliate-network.models.merchant_statement' => MerchantStatement::class,
        ]);
    }

    public function boot(): void
    {
        $app = $this->app;

        $this->loadRoutes();

        if ($this->affiliatesLoaded()) {
            $reversalEventClass = 'AIArmada\\Affiliates\\Events\\AffiliateConversionReversed';

            if (class_exists($reversalEventClass)) {
                Event::listen(
                    $reversalEventClass,
                    ReverseNetworkConversion::class,
                );
            }
        }

        Event::listen(NetworkConversionRecorded::class, NotifyNetworkConversion::class);
    }

    private function loadRoutes(): void
    {
        $routes = __DIR__ . '/Routes/api.php';

        if (! is_file($routes)) {
            return;
        }

        Route::middleware((array) config('affiliate-network.postbacks.middleware', ['api', 'throttle:60,1']))
            ->prefix((string) config('affiliate-network.postbacks.prefix', 'api/affiliate-network'))
            ->group($routes);
    }

    private function affiliatesLoaded(): bool
    {
        return isset(app()->getLoadedProviders()['AIArmada\Affiliates\AffiliatesServiceProvider']);
    }
}
