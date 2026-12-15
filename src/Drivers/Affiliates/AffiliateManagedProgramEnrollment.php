<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use InvalidArgumentException;

final readonly class AffiliateManagedProgramEnrollment implements ManagedProgramEnrollment
{
    public function __construct(private ProgramReferenceReader $programs, private ProgramEnrollment $enrollment) {}

    public function join(string $programId, string $affiliateId, ?string $merchantOwnerType, string | int | null $merchantOwnerId, string $siteId, string $offerId, string $operatorReference, int $connectionIdentity): void
    {
        $this->programs->assertSharedConnection($connectionIdentity);

        if (! $this->programs->existsForOwner($programId, $merchantOwnerType, $merchantOwnerId, $connectionIdentity)) {
            throw new InvalidArgumentException('The managed program does not belong to the merchant scope.');
        }

        $membership = $this->enrollment->join($affiliateId, $programId, new ProgramParticipationScope($siteId, $offerId, $operatorReference));

        if (! $membership->active && ! $membership->isPending()) {
            throw new InvalidArgumentException('The canonical program membership does not permit enrollment.');
        }
    }
}
