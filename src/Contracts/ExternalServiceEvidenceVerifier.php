<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\VerifiedExternalServiceEvidence;

interface ExternalServiceEvidenceVerifier
{
    public function verify(ExternalServiceSubject $subject): ?VerifiedExternalServiceEvidence;
}
