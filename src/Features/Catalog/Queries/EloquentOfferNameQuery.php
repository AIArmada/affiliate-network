<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferNameQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Illuminate\Database\Query\Builder;

final class EloquentOfferNameQuery implements OfferNameQuery
{
    public function forColumn(string $offerIdColumn): Builder
    {
        $offer = new AffiliateOffer;

        return $offer->newQuery()
            ->withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->select($offer->qualifyColumn('name'))
            ->whereColumn($offer->getQualifiedKeyName(), $offerIdColumn)
            ->toBase();
    }
}
