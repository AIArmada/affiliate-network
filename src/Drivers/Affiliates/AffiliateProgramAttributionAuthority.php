<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedCorrection;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedEvent;
use AIArmada\AffiliateNetwork\Drivers\ExternalProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantCorrectionEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventCorrectionClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedInvoiceAllocation;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantCorrection;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final class AffiliateProgramAttributionAuthority implements ProgramAttributionAuthority
{
    public function __construct(private readonly ExternalProgramAttributionAuthority $external) {}

    public function verifyManagedEvent(string $siteId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, CarbonImmutable $occurredAt, ?string $clickId, ?string $redemptionReference): VerifiedManagedEvent
    {
        if (! app()->bound(MerchantEventEvidenceVerifier::class)) {
            throw new InvalidArgumentException('Managed conversion requires independent source event verification.');
        }

        $evidence = app(MerchantEventEvidenceVerifier::class)->verify($siteId, $externalReference, $eventType);

        if ($evidence === null) {
            throw new InvalidArgumentException('Managed conversion source event is not verified.');
        }

        $verified = new VerifiedManagedEvent(
            $evidence->provider,
            $evidence->providerEventId,
            $evidence->scopeReference,
            $evidence->externalReference,
            $evidence->eventType,
            $evidence->revenueMinor,
            mb_strtoupper($evidence->currency),
            $evidence->occurredAt,
            $evidence->engineTouchAt,
            $evidence->networkClickId,
            $evidence->redemptionReference,
            $evidence->localOrderId,
            $evidence->invoiceAllocation?->toArray(),
            $evidence->engineAttributionId,
        );

        $verified->assertMatches($siteId, $externalReference, $eventType, $revenueMinor, $currency, $occurredAt, $clickId, $redemptionReference);

        try {
            app(MerchantEventIdentityClaims::class)->assertOrClaim($evidence);
        } catch (MerchantEventIdentityConflict $exception) {
            throw new CommercialEventConflict($exception->getMessage(), previous: $exception);
        }

        return $verified;
    }

    public function assertManagedEventClaim(VerifiedManagedEvent $event): void
    {
        try {
            app(MerchantEventIdentityClaims::class)->assertClaimed($this->sourceEvent($event));
        } catch (MerchantEventIdentityConflict $exception) {
            throw new CommercialEventConflict($exception->getMessage(), previous: $exception);
        }
    }

    public function bindManagedDecision(VerifiedManagedEvent $event, string $winner, int $connectionIdentity): void
    {
        try {
            app(MerchantEventIdentityClaims::class)->bindPosting($this->sourceEvent($event), $winner, $connectionIdentity);
        } catch (MerchantEventIdentityConflict $exception) {
            throw new CommercialEventConflict($exception->getMessage(), previous: $exception);
        }
    }

    private function sourceEvent(VerifiedManagedEvent $event): VerifiedMerchantEvent
    {
        return new VerifiedMerchantEvent(
            $event->provider,
            $event->providerEventId,
            $event->siteId,
            $event->externalReference,
            $event->eventType,
            $event->revenueMinor,
            $event->currency,
            $event->occurredAt,
            $event->engineTouchAt,
            $event->networkClickId,
            $event->redemptionReference,
            $event->localOrderId,
            $event->invoiceAllocation === null ? null : VerifiedInvoiceAllocation::fromArray($event->invoiceAllocation),
            $event->engineAttributionId,
        );
    }

    public function verifyManagedCorrection(string $siteId, string $externalReference, string $eventType, string $correctionReference, string $operation): VerifiedManagedCorrection
    {
        if (! app()->bound(MerchantCorrectionEvidenceVerifier::class)) {
            throw new InvalidArgumentException('Managed conversion requires independent correction verification.');
        }

        $evidence = app(MerchantCorrectionEvidenceVerifier::class)->verify($siteId, $externalReference, $eventType, $correctionReference, $operation);

        if ($evidence === null || $evidence->scopeReference !== $siteId || $evidence->externalReference !== $externalReference
            || $evidence->eventType !== $eventType || $evidence->correctionReference !== $correctionReference || $evidence->operation !== $operation) {
            throw new InvalidArgumentException('Managed conversion correction is not verified.');
        }

        $verified = new VerifiedManagedCorrection(
            $evidence->provider,
            $evidence->providerCorrectionId,
            $evidence->originalProvider,
            $evidence->originalProviderEventId,
            $evidence->scopeReference,
            $evidence->externalReference,
            $evidence->eventType,
            $evidence->correctionReference,
            $evidence->operation,
            $evidence->previousRevenueMinor,
            $evidence->newRevenueMinor,
            mb_strtoupper($evidence->currency),
            $evidence->occurredAt,
        );

        app(MerchantEventCorrectionClaims::class)->assertOrClaim($evidence, 'network');

        return $verified;
    }

    public function assertManagedCorrectionClaim(VerifiedManagedCorrection $correction, int $connectionIdentity): void
    {
        app(MerchantEventCorrectionClaims::class)->assertClaimed(new VerifiedMerchantCorrection(
            $correction->provider,
            $correction->providerCorrectionId,
            $correction->originalProvider,
            $correction->originalProviderEventId,
            $correction->scopeReference,
            $correction->externalReference,
            $correction->eventType,
            $correction->correctionReference,
            $correction->operation,
            $correction->previousRevenueMinor,
            $correction->newRevenueMinor,
            $correction->currency,
            $correction->occurredAt,
        ), 'network', $connectionIdentity);
    }

    public function decide(?CarbonImmutable $engineTouch, CarbonImmutable $networkTouch, ?string $reportedWinner, ?string $reportedReason, bool $managed): array
    {
        if (! $managed) {
            return $this->external->decide($engineTouch, $networkTouch, $reportedWinner, $reportedReason, false);
        }

        $decision = AttributionDecision::resolve($engineTouch, $networkTouch, true);

        return [
            'attribution_winner' => $decision->winner ?? throw new LogicException('Network touch did not resolve to an attribution decision.'),
            'attribution_decision_reason' => $decision->reason,
        ];
    }
}
