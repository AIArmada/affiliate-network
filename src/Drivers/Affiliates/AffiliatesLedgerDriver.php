<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\NetworkConversionDraft;
use AIArmada\AffiliateNetwork\Data\NetworkPostedConversion;
use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Data\PostedConversion;

final class AffiliatesLedgerDriver implements NetworkLedger
{
    public const string SOURCE = 'marketplace';

    public function __construct(
        private readonly MerchantLedger $merchants,
    ) {}

    public function post(NetworkConversionDraft $draft): ?NetworkPostedConversion
    {
        $posted = $this->merchants->postExternalConversion(new ExternalConversion(
            source: self::SOURCE,
            sourceScope: $draft->siteId,
            sourceRef: $draft->trackingRef,
            affiliateId: $draft->affiliateId,
            revenueMinor: $draft->revenueMinor,
            currency: $draft->currency,
            externalReference: $draft->externalReference,
            commissionMinor: $draft->commissionMinor,
            eventType: $draft->eventType,
            programId: $draft->managedProgramId,
            affiliateLinkId: $draft->canonicalTrackingLinkId,
            affiliatePromotionCodeId: $draft->canonicalPromotionCodeId,
            participationGrantId: $draft->participationGrantId,
            acceptedLegId: $draft->acceptedLegId,
            occurredAt: $draft->occurredAt,
            metadata: array_merge($draft->metadata, [
                'offer_id' => $draft->offerId,
                'link_code' => $draft->linkCode,
                'site_id' => $draft->siteId,
            ]),
        ));

        return $posted === null ? null : self::toNetworkPosted($posted);
    }

    public function findPosted(string $siteId, string $externalReference, string $eventType = 'purchase'): ?NetworkPostedConversion
    {
        $posted = $this->merchants->findPosting(self::SOURCE, $siteId, $externalReference, $eventType);

        return $posted === null ? null : self::toNetworkPosted($posted);
    }

    public function voidPosting(string $siteId, string $externalReference, string $reason, string $eventType = 'purchase'): ?NetworkPostedConversion
    {
        $posted = $this->merchants->voidPosted(self::SOURCE, $siteId, $externalReference, $reason, $eventType);

        return $posted === null ? null : self::toNetworkPosted($posted);
    }

    public function adjustPosting(
        string $siteId,
        string $externalReference,
        string $adjustmentReference,
        int $deltaRevenueMinor,
        int $deltaCommissionMinor,
        string $reason,
        string $eventType = 'purchase',
    ): ?NetworkPostedConversion {
        $posted = $this->merchants->adjustPosted(self::SOURCE, $siteId, $externalReference, $adjustmentReference, $deltaRevenueMinor, $deltaCommissionMinor, $reason, $eventType);

        return $posted === null ? null : self::toNetworkPosted($posted);
    }

    public function rowsForLink(string $linkId): array
    {
        return $this->merchants->postingsForSourceRef(self::SOURCE, $linkId);
    }

    public function postingsForExternalReference(string $externalReference): array
    {
        return $this->merchants->postingsForExternalReference($externalReference);
    }

    private static function toNetworkPosted(PostedConversion $posted): NetworkPostedConversion
    {
        return new NetworkPostedConversion(
            id: $posted->id,
            affiliateCode: $posted->affiliateCode,
            commissionMinor: $posted->commissionMinor,
            commissionCurrency: $posted->commissionCurrency,
            status: $posted->status,
        );
    }
}
