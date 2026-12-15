<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class AuthorizeMerchantLedgerAccess
{
    public function __construct(private SitesApi $sites, private CatalogApi $catalog) {}

    public function offer(string $offerId): string
    {
        $offer = $this->catalog->findOfferUnscoped($offerId);
        if ($offer === null) {
            throw new AuthorizationException('Merchant ledger offer is not accessible.');
        }

        $this->site($offer->siteId);

        return $offer->siteId;
    }

    public function leg(NetworkConversionLeg $leg): string
    {
        $siteId = $this->offer($leg->offer_id);
        if ($leg->site_id !== $siteId) {
            throw new AuthorizationException('Merchant ledger leg does not belong to its offer site.');
        }

        return $siteId;
    }

    public function site(string $siteId): void
    {
        $site = $this->sites->findByIdUnscoped($siteId);
        if ($site === null) {
            throw new AuthorizationException('Merchant ledger site is not accessible.');
        }

        $config = OwnerScopeConfigFactory::fromConfig('affiliate-network.owner');
        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            if ($site->ownerType !== $owner?->getMorphClass()
                || ($site->ownerId === null ? null : (string) $site->ownerId) !== ($owner === null ? null : (string) $owner->getKey())) {
                throw new AuthorizationException('Merchant ledger site belongs to a different owner.');
            }
        }
    }
}
