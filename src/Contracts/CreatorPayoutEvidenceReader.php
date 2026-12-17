<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;
use Carbon\CarbonImmutable;

interface CreatorPayoutEvidenceReader
{
    /**
     * @return list<CreatorPayoutEvidence>|null null when allocation identity cannot be attested for the obligation
     */
    public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null, ?CarbonImmutable $asOf = null): ?array;
}
