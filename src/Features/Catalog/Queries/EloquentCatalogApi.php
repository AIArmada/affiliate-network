<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\DeleteOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CreativeRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferSignalReader;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final class EloquentCatalogApi implements CatalogApi, OfferSignalReader
{
    public function __construct(
        private readonly ResolvePublicOfferQuery $publicOffers,
        private readonly EvaluateOfferRestrictions $restrictions,
        private readonly EvaluateActivePromotion $promotions,
        private readonly SitesApi $sites,
    ) {}

    public function findOfferUnscoped(string $offerId): ?OfferRecord
    {
        return AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->first()
            ?->toRecord();
    }

    public function offerNamesUnscoped(array $offerIds): array
    {
        return AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerIds)
            ->pluck('name', 'id')
            ->all();
    }

    public function lockOfferUnscoped(string $offerId, int $connectionId): ?OfferRecord
    {
        $query = AffiliateOffer::query()->withoutGlobalScopes();
        $connection = $query->getConnection();

        if (spl_object_id($connection) !== $connectionId || $connection->transactionLevel() === 0) {
            throw new LogicException('Offer locking requires the conversion transaction connection.');
        }

        return $query->whereKey($offerId)->lockForUpdate()->first()?->toRecord();
    }

    public function findCreativeUnscoped(string $creativeId): ?CreativeRecord
    {
        return AffiliateOfferCreative::query()
            ->withoutGlobalScopes()
            ->with('media')
            ->whereKey($creativeId)
            ->first()
            ?->toRecord();
    }

    public function findPublicOffer(string $offerId): ?OfferRecord
    {
        return $this->publicOffers->find($offerId)?->toRecord();
    }

    public function wasOfferActiveAt(string $offerId, CarbonImmutable $at): bool
    {
        $offer = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->first();

        return $offer instanceof AffiliateOffer && $offer->wasActiveAt($at);
    }

    public function evaluateRestrictions(OfferRecord $offer, RestrictionContext $context): ?string
    {
        return $this->restrictions->evaluate($offer, $context);
    }

    public function evaluateActivePromotion(OfferRecord $offer, CarbonImmutable $at): ?array
    {
        return $this->promotions->evaluate($offer, $at);
    }

    public function deleteOffersForSite(string $siteId): void
    {
        $offers = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->where('site_id', $siteId)
            ->lazyById(500);

        foreach ($offers as $offer) {
            if (! app(DeleteOffer::class)->execute($offer)) {
                throw new RuntimeException('Offer deletion was cancelled.');
            }
        }
    }

    public function fallbackUrlForOffer(string $offerId): ?string
    {
        $offer = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->first();

        if (! $offer instanceof AffiliateOffer) {
            return null;
        }

        /** @var AffiliateOffer $offer */
        $fallbackUrl = $offer->getAttribute('fallback_url');

        if (is_string($fallbackUrl) && $fallbackUrl !== '') {
            return $fallbackUrl;
        }

        $fallbackOfferId = $offer->getAttribute('fallback_offer_id');

        if (is_string($fallbackOfferId) && $fallbackOfferId !== '') {
            $fallback = AffiliateOffer::query()
                ->withoutGlobalScopes()
                ->whereKey($fallbackOfferId)
                ->first();

            if ($fallback instanceof AffiliateOffer
                && $fallback->isActive()
                && $this->sites->isVerified((string) $fallback->site_id)) {
                $landing = $fallback->getAttribute('landing_url');

                if (is_string($landing) && $landing !== '') {
                    return $landing;
                }
            }
        }

        $default = config('affiliate-network.links.default_fallback_url');

        return is_string($default) && $default !== '' ? $default : null;
    }

    public function findHostManualOfferForSite(string $siteId): ?OfferRecord
    {
        return AffiliateOffer::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)->whereNull('managed_program_id')
            ->where('payout_operator', PayoutOperator::HostManual->value)
            ->where('status', OfferStatus::Published->value)->orderBy('id')->first()?->toRecord();
    }

    public function createHealthProbeOffer(string $siteId): OfferRecord
    {
        $site = $this->sites->lockSiteUnscoped($siteId, spl_object_id((new AffiliateOffer)->getConnection()));

        if ($site === null) {
            throw new RuntimeException('Health probe requires an existing site.');
        }

        $offer = AffiliateOffer::create([
            'site_id' => $siteId,
            'name' => 'Integration health probe',
            'slug' => 'integration-health-probe-' . Str::lower(Str::random(16)),
            'status' => OfferStatus::Published,
            'visibility' => OfferVisibility::Public,
            'source' => 'manual',
            'landing_url' => 'https://' . $site->domain . '/',
            'payout_operator' => PayoutOperator::HostManual,
            'rate_base_bp' => 1000,
            'currency' => mb_strtoupper((string) ($site->budgetCurrency ?? config('affiliate-network.currency.default', 'MYR'))),
            'requires_approval' => false,
            'allow_deep_linking' => false,
            'published_at' => CarbonImmutable::now(),
        ]);

        return $offer->toRecord();
    }

    public function countPublishedOffersUnscoped(): int
    {
        return AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)->where('status', OfferStatus::Published)->count();
    }

    public function findSignalOffer(string $id): ?array
    {
        $offer = AffiliateOffer::query()->withoutGlobalScopes()->whereKey($id)->first();

        return $offer === null ? null : [
            'site_id' => $offer->site_id,
            'status' => $offer->status->value,
            'created_at' => $offer->created_at->toIso8601String(),
            'updated_at' => $offer->updated_at->toIso8601String(),
        ];
    }
}
