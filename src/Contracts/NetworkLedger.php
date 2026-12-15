<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\NetworkConversionDraft;
use AIArmada\AffiliateNetwork\Data\NetworkPostedConversion;

/**
 * Persist network conversions to the system of record for money.
 *
 * Posting is idempotent on (merchant site, external reference, event type):
 * redeliveries return the existing posting. A null return means the
 * draft references an unknown affiliate and nothing was posted.
 */
interface NetworkLedger
{
    public function post(NetworkConversionDraft $draft): ?NetworkPostedConversion;

    public function findPosted(string $siteId, string $externalReference, string $eventType = 'purchase'): ?NetworkPostedConversion;

    /**
     * Retract a posting (refund/void). Idempotent; null when never posted.
     */
    public function voidPosting(string $siteId, string $externalReference, string $reason, string $eventType = 'purchase'): ?NetworkPostedConversion;

    public function adjustPosting(
        string $siteId,
        string $externalReference,
        string $adjustmentReference,
        int $deltaRevenueMinor,
        int $deltaCommissionMinor,
        string $reason,
        string $eventType = 'purchase',
    ): ?NetworkPostedConversion;

    /**
     * Ledger legs for one link, for counter reconciliation.
     *
     * @return array<int, array{commission_currency: string|null, value_minor: int, commission_minor: int, conversion_type: string|null, event_type: string}>
     */
    public function rowsForLink(string $linkId): array;

    /**
     * Active merchant postings sharing one external reference, all origins.
     *
     * @return array<int, array{origin: string|null, source_scope: string|null, source_ref: string|null, commission_currency: string|null, commission_minor: int, event_type: string}>
     */
    public function postingsForExternalReference(string $externalReference): array;
}
