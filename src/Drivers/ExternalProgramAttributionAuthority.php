<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedCorrection;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedEvent;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class ExternalProgramAttributionAuthority implements ProgramAttributionAuthority
{
    public function verifyManagedEvent(string $siteId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, CarbonImmutable $occurredAt, ?string $clickId, ?string $redemptionReference): VerifiedManagedEvent
    {
        throw AffiliatesNotInstalled::forFeature('managed source event verification');
    }

    public function assertManagedEventClaim(VerifiedManagedEvent $event): void
    {
        throw AffiliatesNotInstalled::forFeature('managed source event verification');
    }

    public function bindManagedDecision(VerifiedManagedEvent $event, string $winner, int $connectionIdentity): void
    {
        throw AffiliatesNotInstalled::forFeature('managed source event posting');
    }

    public function verifyManagedCorrection(string $siteId, string $externalReference, string $eventType, string $correctionReference, string $operation): VerifiedManagedCorrection
    {
        throw AffiliatesNotInstalled::forFeature('managed source correction verification');
    }

    public function assertManagedCorrectionClaim(VerifiedManagedCorrection $correction, int $connectionIdentity): void
    {
        throw AffiliatesNotInstalled::forFeature('managed source correction verification');
    }

    public function decide(?CarbonImmutable $engineTouch, CarbonImmutable $networkTouch, ?string $reportedWinner, ?string $reportedReason, bool $managed): array
    {
        if ($managed) {
            throw AffiliatesNotInstalled::forFeature('managed program attribution');
        }

        if (! in_array($reportedWinner, ['engine', 'network'], true) || $reportedReason === null || mb_trim($reportedReason) === '') {
            throw new InvalidArgumentException('An external program must provide its verified attribution decision.');
        }

        return [
            'attribution_winner' => $reportedWinner,
            'attribution_decision_reason' => $reportedReason,
        ];
    }
}
