<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionLinks;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use LogicException;

final readonly class AffiliateManagedPromotionLinks implements ManagedPromotionLinks
{
    public function __construct(
        private TrackingLinkAdministration $administration,
        private TrackingLinkReader $reader,
        private AffiliateAccessGuard $access,
    ) {}

    public function create(string $affiliateId, string $programId, string $destination, string $verifiedHost, string $parameter, array $attributes, int $connectionIdentity, ?string $grantId): array
    {
        $this->access->assertConnection($connectionIdentity);
        $attributes['program_id'] = $programId;
        $link = $this->administration->createForExternalReferral($affiliateId, $destination, $verifiedHost, $parameter, $attributes, $grantId);

        if ($link->publicLinkId === null) {
            throw new LogicException('Managed tracking link is missing its public link.');
        }

        return ['trackingLinkId' => $link->id, 'publicLinkId' => $link->publicLinkId];
    }

    public function isActive(string $trackingLinkId, string $affiliateId, string $publicLinkId, string $programId, ?string $grantId): bool
    {
        return $this->reader->isActiveExternalReferral($trackingLinkId, $affiliateId, $publicLinkId, $programId, $grantId);
    }

    public function lockForConversion(string $trackingLinkId, string $affiliateId, string $programId, ?string $grantId, int $connectionIdentity): bool
    {
        return $this->reader->lockExternalReferral($trackingLinkId, $affiliateId, $programId, $connectionIdentity, $grantId);
    }

    public function delete(string $trackingLinkId): bool
    {
        return $this->administration->delete($trackingLinkId);
    }
}
