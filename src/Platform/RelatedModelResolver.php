<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Platform;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class RelatedModelResolver
{
    /** @return class-string<Model> */
    public static function resolve(string $key): string
    {
        $model = config('affiliate-network.models.' . $key);

        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            throw new InvalidArgumentException(sprintf('Affiliate network model [%s] must extend Eloquent Model.', $key));
        }

        return $model;
    }
}
