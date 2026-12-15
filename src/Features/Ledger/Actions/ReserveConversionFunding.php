<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class ReserveConversionFunding
{
    public function __construct(
        private CatalogApi $catalog,
        private SitesApi $sites,
        private CheckOfferCaps $caps,
    ) {}

    public function execute(string $offerId, string $affiliateId, string $siteId, int $commissionMinor, int $payoutMinor, string $commissionCurrency, CarbonImmutable $occurredAt, int $connectionIdentity): void
    {
        $offer = $this->catalog->lockOfferUnscoped($offerId, $connectionIdentity);
        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($offer === null || $offer->siteId !== $siteId || $site === null || ! $site->isVerified()) {
            throw new InvalidArgumentException('Commercial funding requires a verified merchant site and matching offer.');
        }

        if ($commissionMinor !== 0 && $site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $commissionCurrency) {
            throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
        }

        $this->caps->check($offerId, $affiliateId, $payoutMinor, $occurredAt, $commissionMinor);

        if ($site->prepaidBalanceMinor === null || $commissionMinor === 0) {
            return;
        }

        if ($site->prepaidBalanceMinor < $commissionMinor) {
            throw CapExceededException::forOffer($offerId, 'site_prepaid_balance');
        }

        $this->sites->adjustPrepaidBalance($siteId, -$commissionMinor);
    }

    public function adjust(string $offerId, string $siteId, int $commissionDelta, int $payoutDelta, string $commissionCurrency, CarbonImmutable $at, int $connectionIdentity): void
    {
        $offer = $this->catalog->lockOfferUnscoped($offerId, $connectionIdentity);
        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($offer === null || $offer->siteId !== $siteId || $site === null) {
            throw new InvalidArgumentException('Commercial adjustment requires an existing merchant site and matching offer.');
        }

        if ($commissionDelta !== 0 && $site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $commissionCurrency) {
            throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
        }

        if ($commissionDelta > 0 || $payoutDelta > 0) {
            if (! $site->isVerified()) {
                throw new InvalidArgumentException('Increasing a commercial obligation requires a verified merchant site.');
            }

            $this->caps->check($offerId, proposedPayoutMinor: $payoutDelta, at: $at, proposedCommissionMinor: $commissionDelta, adjustment: true);
        }

        if ($site->prepaidBalanceMinor === null || $commissionDelta === 0) {
            return;
        }

        if ($commissionDelta > $site->prepaidBalanceMinor) {
            throw CapExceededException::forOffer($offerId, 'site_prepaid_balance');
        }

        $this->sites->adjustPrepaidBalance($siteId, -$commissionDelta);
    }
}
