<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\Affiliates\Features\Attribution\Api\ExternalReferralAuthorization;

final readonly class AffiliateExternalReferralAuthorization implements ExternalReferralAuthorization
{
    public function __construct(private AttributionApi $attribution) {}

    public function allows(string $trackingLinkId, string $publicLinkId): bool
    {
        return $this->attribution->findManagedLinkByPublicIdUnscoped($publicLinkId)?->canonicalTrackingLinkId === $trackingLinkId;
    }
}
