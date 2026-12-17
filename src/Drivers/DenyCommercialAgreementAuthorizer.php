<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;

final class DenyCommercialAgreementAuthorizer implements CommercialAgreementAuthorizer
{
    public function assertCanPropose(string $offerId, string $affiliateId, ?string $actorReference): void
    {
        throw new AuthorizationException('Commercial agreement authority is not configured for proposals.');
    }

    public function assertCanAccept(string $agreementId, ?string $proposedBy, ?string $actorReference): void
    {
        throw new AuthorizationException('Commercial agreement authority is not configured for acceptance.');
    }

    public function assertCanManage(string $agreementId, ?string $actorReference): void
    {
        throw new AuthorizationException('Commercial agreement authority is not configured for management.');
    }
}
