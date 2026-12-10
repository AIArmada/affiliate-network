<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites;

use AIArmada\AffiliateNetwork\Contracts\SiteVerificationStrategy;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\VerifySiteByStrategy;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Queries\EloquentSitesApi;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(SitesApi::class, EloquentSitesApi::class);

        config(['affiliate-network.models.site' => AffiliateSite::class]);

        $app->tag([
            Extensions\DnsVerificationStrategy::class,
            Extensions\FileVerificationStrategy::class,
            Extensions\MetaTagVerificationStrategy::class,
        ], SiteVerificationStrategy::class);

        $app->when(VerifySiteByStrategy::class)
            ->needs('$verificationStrategies')
            ->give(static fn (): iterable => $app->tagged(SiteVerificationStrategy::class));
    }
}
