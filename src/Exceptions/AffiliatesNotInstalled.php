<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Exceptions;

use RuntimeException;

final class AffiliatesNotInstalled extends RuntimeException
{
    public static function forFeature(string $feature): self
    {
        return new self(sprintf(
            'aiarmada/affiliates is required for %s. Install the package and explicitly enable affiliate-network.integrations.affiliates.enabled.',
            $feature,
        ));
    }
}
