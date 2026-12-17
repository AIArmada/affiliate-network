<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

interface CommercialAgreementAuthorizer
{
    public function assertCanPropose(string $offerId, string $affiliateId, ?string $actorReference): void;

    public function assertCanAccept(string $agreementId, ?string $proposedBy, ?string $actorReference): void;

    public function assertCanManage(string $agreementId, ?string $actorReference): void;
}
