<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Contracts\CreatorPostbackTransport;
use AIArmada\AffiliateNetwork\Contracts\DnsResolver;
use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Contracts\NotificationDispatcher;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Contracts\SiteContentClient;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesIntegration;
use AIArmada\AffiliateNetwork\Drivers\CommunicationsNotificationDriver;
use AIArmada\AffiliateNetwork\Drivers\DenyCommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Drivers\ExternalProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Drivers\HttpCreatorPostbackDriver;
use AIArmada\AffiliateNetwork\Drivers\HttpSiteContentDriver;
use AIArmada\AffiliateNetwork\Drivers\NativeDnsDriver;
use AIArmada\AffiliateNetwork\Drivers\PayoutFulfillmentRouter;
use AIArmada\AffiliateNetwork\Drivers\RemoteCatalogHttpDriver;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\EntryPoints\Console\ArchiveExpiredOffersCommand;
use AIArmada\AffiliateNetwork\Features\Catalog\EntryPoints\Console\SyncSiteOffersCommand;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console\GenerateMerchantStatementsCommand;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console\IntegrationHealthCommand;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console\LockMaturedLegsCommand;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console\ReconcileNetworkLedgerCommand;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Console\SendFundingAlertsCommand;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackDelivery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackEndpoint;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class AffiliateNetworkServiceProvider extends PackageServiceProvider
{
    public const string LOCAL_READER_KEY = 'affiliate-network.catalog.local-reader';

    public function configurePackage(Package $package): void
    {
        $package
            ->name('affiliate-network')
            ->hasConfigFile('affiliate-network')
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                ArchiveExpiredOffersCommand::class,
                SyncSiteOffersCommand::class,
                LockMaturedLegsCommand::class,
                ReconcileNetworkLedgerCommand::class,
                GenerateMerchantStatementsCommand::class,
                SendFundingAlertsCommand::class,
                IntegrationHealthCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\Attribution\FeatureServiceProvider::class);
        $this->app->register(Features\Catalog\FeatureServiceProvider::class);
        $this->app->register(Features\Enrollment\FeatureServiceProvider::class);
        $this->app->register(Features\Ledger\FeatureServiceProvider::class);
        $this->app->register(Features\Postbacks\FeatureServiceProvider::class);
        $this->app->register(Features\Sites\FeatureServiceProvider::class);

        $this->app->bind(AffiliateIdentityResolver::class, UserKeyIdentityDriver::class);
        $this->app->bind(Fulfillment::class, PayoutFulfillmentRouter::class);
        $this->app->bind(ProgramAttributionAuthority::class, ExternalProgramAttributionAuthority::class);
        $this->app->bind(NotificationDispatcher::class, CommunicationsNotificationDriver::class);
        $this->app->bind(SiteContentClient::class, HttpSiteContentDriver::class);
        $this->app->bind(DnsResolver::class, NativeDnsDriver::class);
        $this->app->bind(CatalogReader::class, RemoteCatalogHttpDriver::class);
        $this->app->bind(CreatorPostbackTransport::class, HttpCreatorPostbackDriver::class);
        $this->app->bind(CommercialAgreementAuthorizer::class, DenyCommercialAgreementAuthorizer::class);

        $this->app->booting(function (): void {
            if (config('affiliate-network.integrations.affiliates.enabled', false)) {
                AffiliatesIntegration::register($this->app);
            }
        });
    }

    public function packageBooted(): void
    {
        if (config('affiliate-network.checkout.enabled', false)
            && ! config('affiliate-network.integrations.affiliates.enabled', false)) {
            throw new LogicException('Network checkout requires explicit Affiliates integration.');
        }

        if (config('affiliate-network.integrations.affiliates.enabled', false)
            && ! $this->app->bound(Contracts\NetworkLedger::class)) {
            throw new LogicException('Affiliates integration was not registered before application boot.');
        }

        $this->registerMorphMap();
    }

    private function registerMorphMap(): void
    {
        Relation::morphMap([
            'affiliate_site' => AffiliateSite::class,
            'affiliate_offer_category' => AffiliateOfferCategory::class,
            'affiliate_offer' => AffiliateOffer::class,
            'affiliate_offer_creative' => AffiliateOfferCreative::class,
            'affiliate_offer_application' => AffiliateOfferApplication::class,
            'affiliate_offer_invitation' => AffiliateOfferInvitation::class,
            'affiliate_offer_agreement' => AffiliateOfferAgreement::class,
            'affiliate_offer_link' => AffiliateOfferLink::class,
            'affiliate_offer_coupon' => AffiliateOfferCoupon::class,
            'network_conversion_leg' => NetworkConversionLeg::class,
            'merchant_statement' => MerchantStatement::class,
            'creator_postback_endpoint' => CreatorPostbackEndpoint::class,
            'creator_postback_delivery' => CreatorPostbackDelivery::class,
        ]);
    }
}
