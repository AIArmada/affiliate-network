<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\ExternalCommissionOutcome;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedEvent;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedRedemption;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class RecordNetworkConversion
{
    public function __construct(
        private readonly PostConversionLeg $postConversionLeg,
        private readonly AttributionApi $attribution,
        private readonly SitesApi $sites,
        private readonly Fulfillment $fulfillment,
        private readonly FulfillConversionLeg $fulfillConversionLeg,
        private readonly AffiliateIdentityResolver $identities,
        private readonly ?PostbacksApi $postbacks = null,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function execute(
        string $offerId,
        string $affiliateId,
        int $revenueMinor,
        ?string $currency,
        string $externalReference,
        string $eventType = 'purchase',
        LegStatus $status = LegStatus::Posted,
        ?string $linkId = null,
        ?string $couponCode = null,
        ?string $linkCode = null,
        ?string $subId = null,
        ?string $subId2 = null,
        ?string $subId3 = null,
        array $metadata = [],
        ?string $country = null,
        ?string $channel = null,
        ?string $device = null,
        ?CarbonImmutable $occurredAt = null,
        ?ExternalCommissionOutcome $externalCommission = null,
        ?VerifiedManagedRedemption $redemption = null,
        ?string $verifiedClickId = null,
        ?string $localOrderId = null,
        ?VerifiedManagedEvent $sourceEvidence = null,
        ?string $authenticatedSiteId = null,
    ): NetworkConversionLeg {
        if (mb_trim($externalReference) === '') {
            throw new InvalidArgumentException('Network conversions require a non-empty external reference.');
        }

        $identity = $this->identities->find($affiliateId);
        $owner = $identity === null
            ? null
            : OwnerContext::fromTypeAndIdOrFail($identity->ownerType, $identity->ownerId);

        return OwnerContext::withOwner($owner, fn (): NetworkConversionLeg => $this->record(
            offerId: $offerId,
            affiliateId: $affiliateId,
            revenueMinor: $revenueMinor,
            currency: $currency,
            externalReference: $externalReference,
            eventType: $eventType,
            status: $status,
            linkId: $linkId,
            couponCode: $couponCode,
            linkCode: $linkCode,
            subId: $subId,
            subId2: $subId2,
            subId3: $subId3,
            metadata: $metadata,
            country: $country,
            channel: $channel,
            device: $device,
            occurredAt: $occurredAt,
            externalCommission: $externalCommission,
            redemption: $redemption,
            verifiedClickId: $verifiedClickId,
            localOrderId: $localOrderId,
            sourceEvidence: $sourceEvidence,
            authenticatedSiteId: $authenticatedSiteId,
        ));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function record(
        string $offerId,
        string $affiliateId,
        int $revenueMinor,
        ?string $currency,
        string $externalReference,
        string $eventType,
        LegStatus $status,
        ?string $linkId,
        ?string $couponCode,
        ?string $linkCode,
        ?string $subId,
        ?string $subId2,
        ?string $subId3,
        array $metadata,
        ?string $country,
        ?string $channel,
        ?string $device,
        ?CarbonImmutable $occurredAt,
        ?ExternalCommissionOutcome $externalCommission,
        ?VerifiedManagedRedemption $redemption,
        ?string $verifiedClickId,
        ?string $localOrderId,
        ?VerifiedManagedEvent $sourceEvidence,
        ?string $authenticatedSiteId,
    ): NetworkConversionLeg {
        $post = $this->postConversionLeg->prepare(
            offerId: $offerId,
            affiliateId: $affiliateId,
            revenueMinor: $revenueMinor,
            currency: $currency,
            externalReference: $externalReference,
            eventType: $eventType,
            status: $status,
            siteId: $authenticatedSiteId,
            linkId: $linkId,
            country: $country,
            channel: $channel,
            device: $device,
            couponCode: $couponCode,
            linkCode: $linkCode,
            subId: $subId,
            subId2: $subId2,
            subId3: $subId3,
            metadata: $metadata,
            occurredAt: $occurredAt,
            externalCommission: $externalCommission,
            redemption: $redemption,
            verifiedClickId: $verifiedClickId,
            localOrderId: $localOrderId,
            sourceEvidence: $sourceEvidence,
        );

        $leg = (new NetworkConversionLeg)->getConnection()->transaction(function () use ($post, $linkId): NetworkConversionLeg {
            $leg = $post();

            if ($linkId !== null && $linkId !== '' && $leg->wasRecentlyCreated) {
                $this->attribution->recordLinkCounters($linkId, $this->counterRevenue($leg), 1);
            }

            if ($leg->wasRecentlyCreated && $leg->status === LegStatus::Posted) {
                $site = $leg->site_id === null ? null : $this->sites->findByIdUnscoped($leg->site_id);

                if ($site !== null && ! $site->requireSettledForPayout && $this->fulfillment->fulfillsAutomatically($leg->payout_operator)) {
                    $this->fulfillConversionLeg->execute((string) $leg->getKey());
                    $leg->refresh();
                }
            }

            return $leg;
        });

        if ($leg->wasRecentlyCreated && $leg->status !== LegStatus::Provisional) {
            $this->dispatchRecorded($leg);
        } elseif (! $leg->wasRecentlyCreated && $leg->status !== LegStatus::Provisional) {
            ($this->postbacks ?? app(PostbacksApi::class))->enqueueForLeg($leg->toSnapshot(), PostbackEventType::ConversionRecorded);
        }

        return $leg;
    }

    private function counterRevenue(NetworkConversionLeg $leg): int
    {
        return (int) $leg->revenue_minor;
    }

    private function dispatchRecorded(NetworkConversionLeg $leg): void
    {
        $snapshot = $leg->toSnapshot();

        event(new NetworkConversionRecorded(
            leg: $snapshot,
            counterRevenueMinor: (int) $leg->revenue_minor,
            currency: $leg->revenue_currency,
        ));
    }
}
