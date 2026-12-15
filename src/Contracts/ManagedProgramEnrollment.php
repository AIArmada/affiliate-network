<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

interface ManagedProgramEnrollment
{
    public function join(string $programId, string $affiliateId, ?string $merchantOwnerType, string | int | null $merchantOwnerId, string $siteId, string $offerId, string $operatorReference, int $connectionIdentity): void;
}
