<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

use Illuminate\Database\Query\Builder;

interface OfferNameQuery
{
    public function forColumn(string $offerIdColumn): Builder;
}
