<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Queries;

use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class SiteLookupQuery
{
    public function findById(string $siteId): ?AffiliateSite
    {
        return $this->siteModel()::query()->whereKey($siteId)->first();
    }

    public function findByIdUnscoped(string $siteId): ?AffiliateSite
    {
        return $this->siteModel()::query()->withoutGlobalScopes()->whereKey($siteId)->first();
    }

    public function findByIdOrDomainUnscoped(string $identifier): ?AffiliateSite
    {
        $identifier = mb_trim($identifier);

        if ($identifier === '') {
            return null;
        }

        $query = $this->siteModel()::query()->withoutGlobalScopes();

        if (Str::isUuid($identifier)) {
            return $query->whereKey($identifier)->first();
        }

        return $query->where('domain', mb_strtolower($identifier))->first();
    }

    /** @return class-string<AffiliateSite> */
    public function siteModel(): string
    {
        $model = RelatedModelResolver::resolve('site');

        if (! is_a($model, AffiliateSite::class, true)) {
            throw new InvalidArgumentException('Configured site model must extend AffiliateSite.');
        }

        return $model;
    }
}
