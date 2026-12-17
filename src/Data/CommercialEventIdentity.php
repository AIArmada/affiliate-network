<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use InvalidArgumentException;

final class CommercialEventIdentity
{
    public static function key(string $siteId, string $externalReference, string $eventType): string
    {
        $siteId = mb_trim($siteId);
        $externalReference = mb_trim($externalReference);
        $eventType = mb_trim($eventType);

        if ($siteId === '' || $externalReference === '' || $eventType === '') {
            throw new InvalidArgumentException('A commercial event requires a site, external reference and event type.');
        }

        return 'leg:' . hash('sha256', json_encode([$siteId, $externalReference, $eventType], JSON_THROW_ON_ERROR));
    }
}
