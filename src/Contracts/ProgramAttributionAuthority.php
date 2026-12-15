<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\VerifiedManagedCorrection;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedEvent;
use Carbon\CarbonImmutable;

interface ProgramAttributionAuthority
{
    public function verifyManagedEvent(string $siteId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, CarbonImmutable $occurredAt, ?string $clickId, ?string $redemptionReference): VerifiedManagedEvent;

    public function assertManagedEventClaim(VerifiedManagedEvent $event): void;

    public function bindManagedDecision(VerifiedManagedEvent $event, string $winner, int $connectionIdentity): void;

    public function verifyManagedCorrection(string $siteId, string $externalReference, string $eventType, string $correctionReference, string $operation): VerifiedManagedCorrection;

    public function assertManagedCorrectionClaim(VerifiedManagedCorrection $correction, int $connectionIdentity): void;

    /** @return array{attribution_winner: string, attribution_decision_reason: string} */
    public function decide(?CarbonImmutable $engineTouch, CarbonImmutable $networkTouch, ?string $reportedWinner, ?string $reportedReason, bool $managed): array;
}
