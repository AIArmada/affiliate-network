---
title: Services
---

# Services Reference

There is no service layer. Every write is a named feature `Action`; every read is
a feature `Query` or `Api`. Inject them through Laravel's container and call
`execute()` (or the documented read method). None use `AsAction`.

> **warning**
> Breaking change from the pre-Dune layout: `AIArmada\AffiliateNetwork\{Services,Adapters,Strategies,Support}\*`
> no longer exists. Use `Features\<Feature>\Actions`, `Features\<Feature>\Queries`,
> `Features\<Feature>\Api`, `Contracts\*`, `Drivers\*`, and `Platform\*`.

## Signature index by feature

### Sites

| Action | Signature |
|---|---|
| `CreateSite` | `execute(array $data): AffiliateSite` |
| `RegisterSite` | `execute(Model $owner, array $data): AffiliateSite` |
| `UpdateSite` | `execute(AffiliateSite $site, array $data): AffiliateSite` |
| `VerifySite` | `execute(AffiliateSite $site, ?string $method = null): AffiliateSite` |
| `VerifySiteByStrategy` | `execute(AffiliateSite $site, string $method): AffiliateSite`; `getInstructions(AffiliateSite $site, string $method): array`; `strategies(): list<SiteVerificationStrategy>`; `hasStrategy(string $method): bool` |
| `GenerateVerificationToken` | `execute(AffiliateSite $site): string` |
| `RejectSite` / `SuspendSite` / `ReinstateSite` | `execute(AffiliateSite $site): AffiliateSite` |
| `IssueCatalogToken` | `execute(AffiliateSite $site): string` |
| `RotateCatalogToken` | `execute(AffiliateSite $site): string` |
| `RecordSiteSyncStatus` | `execute(string $siteId, SiteSyncStatus $status): void` |
| `AdjustMerchantPrepaidBalance` | `execute(string $siteId, int $deltaMinor): int` |
| `DeleteSite` | `execute(AffiliateSite $site): bool` |

`CreateSite`/`UpdateSite` validate and normalize domain/token input through the
shared `ValidatesSiteInput` concern. Changing a verified site's domain resets it
to `pending`, clears `verified_at`, and mints a fresh verification token.

### Catalog

| Action | Signature |
|---|---|
| `CreateOffer` | `execute(SiteRecord $site, array $data): AffiliateOffer` |
| `SubmitOffer` | `execute(SiteRecord $site, array $data): AffiliateOffer` (always `draft`) |
| `UpdateOffer` | `execute(AffiliateOffer $offer, array $data, bool $fromCatalogSync = false): AffiliateOffer` |
| `PublishOffer` | `execute(AffiliateOffer $offer): AffiliateOffer` |
| `ArchiveOffer` | `execute(AffiliateOffer $offer): AffiliateOffer` |
| `DeleteOffer` | `execute(AffiliateOffer $offer): bool` |
| `ArchiveExpiredOffers` | `execute(CarbonImmutable $threshold, bool $dryRun = false): int` |
| `SyncSiteOffers` | `execute(SiteRecord $site, ?string $programId = null): array`; `sync(SiteRecord $site, string $programId): array`; `syncAll(SiteRecord $site): array` |
| `SyncOfferCreatives` | `execute(AffiliateOffer $offer, array $creatives): void`; `normalize(mixed $creatives): array` |
| `CreateCategory` / `UpdateCategory` | `execute(array $data): AffiliateOfferCategory` / `execute(AffiliateOfferCategory $category, array $data): AffiliateOfferCategory` |
| `CreateCreative` / `UpdateCreative` | `execute(AffiliateOffer $offer, array $data): AffiliateOfferCreative` / `execute(AffiliateOfferCreative $creative, array $data): AffiliateOfferCreative` |
| `DeleteCategory` / `DeleteCreative` | `execute(AffiliateOfferCategory $category): bool` / `execute(AffiliateOfferCreative $creative): bool` |

`CreateOffer` takes a `SiteRecord` **from `SitesApi`**, not an `AffiliateSite`
model. `UpdateOffer` flips `source` to `manual` on rate-block edits unless
called from catalog sync.

### Enrollment

| Action | Signature |
|---|---|
| `ApplyToOffer` | `execute(string $offerId, string $affiliateId, ?string $reason = null, ?string $invitationToken = null, ?RestrictionContext $restrictionContext = null): AffiliateOfferApplication` |
| `ApproveApplication` | `execute(AffiliateOfferApplication $application, ?string $reviewedBy = null): AffiliateOfferApplication` |
| `RejectApplication` | `execute(AffiliateOfferApplication $application, string $reason, ?string $reviewedBy = null): AffiliateOfferApplication` |
| `RevokeApplication` | `execute(AffiliateOfferApplication $application, string $reason, ?string $reviewedBy = null): AffiliateOfferApplication` |
| `InviteAffiliateToOffer` | `execute(string $offerId, ?string $affiliateId = null, ?string $invitedBy = null, ?CarbonImmutable $expiresAt = null, bool $autoApprove = true, array $metadata = []): AffiliateOfferInvitation` |
| `AcceptOfferInvitation` | `execute(string $token, string $affiliateId, ?string $reason = null): AffiliateOfferApplication` |
| `RevokeOfferInvitation` | `execute(AffiliateOfferInvitation $invitation): AffiliateOfferInvitation` |
| `ProposeOfferAgreement` | `execute(string $offerId, string $affiliateId, array $data, ?string $renewedFromId = null, ?string $actorReference = null): AffiliateOfferAgreement` |
| `RenewOfferAgreement` | `execute(string $agreementId, array $overrides = [], ?string $actorReference = null): AffiliateOfferAgreement` |
| `TerminateOfferAgreement/RejectOfferAgreement` | `execute(AffiliateOfferAgreement $deal): AffiliateOfferAgreement` |
| `DeleteOfferEnrollments` | `execute(string $offerId): void` |

`ApplyToOffer` takes an affiliate **id string**, not a model. It dispatches
`ApplicationSubmitted` first and `ApplicationApproved` after commit when the
result is auto-approved.

### Attribution

| Action | Signature |
|---|---|
| `CreateOfferLink` | `execute(string $offerId, string $affiliateId, array $options = []): AffiliateOfferLink` |
| `CreateCreativeLink` | `execute(string $creativeId, string $affiliateId, array $options = []): AffiliateOfferLink` |
| `DeactivateOfferLink` | `execute(string $linkId): void` |
| `SynchronizeLinkClicks` | `execute(string $publicLinkId, string $subjectType, string $subjectId, string $clickId): void` — project the persisted Links human-click total without incrementing on replay. |
| `RecordLinkCounters` | `execute(string $linkId, int $revenueDeltaMinor, int $conversionDelta = 1): void` |
| `RecountLinkCounters` | `execute(string $linkId, int $conversions, int $revenueMinor): void` |
| `DeleteOfferLinks` | `execute(string $offerId): void` |
| `AssignOfferCoupon` | `execute(string $offerId, string $affiliateId, string $code, ?CarbonImmutable $startsAt = null, ?CarbonImmutable $endsAt = null, ?array $metadata = null): AffiliateOfferCoupon` |
| `RevokeOfferCoupon` | `execute(string $couponId): void` |

`CreateOfferLink` options: `target_url`, `sub_id`, `sub_id_2`, `sub_id_3`,
`is_active`, `metadata`, `link_style` (`short`/`branded`), `link_label`,
`custom_parameters`, `expires_at`.

### Ledger

| Action | Signature |
|---|---|
| `RecordNetworkConversion` | `execute(string $offerId, string $affiliateId, int $revenueMinor, ?string $currency, string $externalReference, string $eventType = 'purchase', LegStatus $status = LegStatus::Posted, ?string $linkId = null, ?string $couponCode = null, ?string $linkCode = null, ?string $subId = null, ?string $subId2 = null, ?string $subId3 = null, array $metadata = [], ?string $country = null, ?string $channel = null, ?string $device = null, ?CarbonImmutable $occurredAt = null, ?ExternalCommissionOutcome $externalCommission = null): NetworkConversionLeg` |
| `PostConversionLeg` | `execute(string $offerId, string $affiliateId, int $revenueMinor, ?string $currency, string $externalReference, string $eventType = 'purchase', LegStatus $status = LegStatus::Posted, ?string $linkId = null, ?string $couponCode = null, ?string $siteId = null, ?string $linkCode = null, ?string $subId = null, ?string $subId2 = null, ?string $subId3 = null, array $metadata = [], ?CarbonImmutable $occurredAt = null, ?string $country = null, ?string $channel = null, ?string $device = null, ?ExternalCommissionOutcome $externalCommission = null): NetworkConversionLeg` |
| `ConfirmConversionLeg` | `execute(NetworkConversionLeg $leg, array $decisionMetadata = []): NetworkConversionLeg` |
| `SupersedeConversionLeg` | `execute(NetworkConversionLeg $leg, string $reason, array $decisionMetadata = []): NetworkConversionLeg` |
| `LockMaturedLegs` | `execute(?CarbonImmutable $asOf = null): list<string>` |
| `ReverseConversionLeg` | `execute(string $legId, string $reason): NetworkConversionLeg` |
| `AdjustConversionLeg` | `execute(string $legId, string $adjustmentReference, ?int $deltaRevenueMinor, string $reason, ?int $newRevenueMinor = null, ?int $newCommissionMinor = null, ?string $commissionEvidenceReference = null): NetworkConversionLeg` |
| `FulfillConversionLeg` | `execute(string $legId, ?string $reference = null): NetworkConversionLeg` |
| `CheckOfferCaps` | `checkReason(string $offerId, ?string $affiliateId = null, int $proposedPayoutMinor = 0, ?CarbonImmutable $at = null): ?string`; `check(...): void` |
| `GenerateMerchantStatement` | `execute(string $siteId, string $currency, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): MerchantStatement` |
| `IssueMerchantStatement` | `execute(string $statementId): MerchantStatement`; `assertIssuable(MerchantStatement $statement): void` |
| `RecordMerchantPayment` | `execute(string $statementId, string $paymentReference): MerchantStatement`; requires a bound `MerchantPaymentVerifier` returning independently verified evidence for the exact statement, site, currency and positive amount no greater than the outstanding commission. Partial receipts accumulate and do not release creator payouts until the statement is fully settled. |
| `VoidMerchantStatement` | `execute(string $statementId): MerchantStatement` |
| `ReconcileOfferLedger` | `execute(string $offerId, bool $repairCounters = false): array` |
| `RecordOrderAttribution` | `writeTouch(Order $order, ?string $clickedAt): void`; `writeAttribution(Order $order, array $attribution): void`; `writeDecision(Order $order, array $metadata, string $winner, string $reason): void` |

> **warning**
> `RecordNetworkConversion` and `PostConversionLeg` take **scalar IDs** —
> `(string $offerId, string $affiliateId, ...)` — never an `AffiliateOfferLink`
> model. Pass `$link->getKey()` as `$linkId`. The `network` link id may be omitted
> for coupon-only attributions; supply `couponCode` on
> `PostConversionLeg` instead.

Adjustments reserve or release merchant prepaid funding in the same transaction as their ledger companion. Positive adjustments must respect merchant spend and offer payout caps; they do not consume another conversion slot. Monetary cap totals include signed adjustment companions in their posting period but not reversal companions, retaining the existing gross conversion-count policy.

`LockMaturedLegs` locks and automatically fulfills each leg in one transaction: a fulfillment failure rolls that leg back to pending, does not block other matured legs, and the run ends with a `RuntimeException` naming the failed count so schedulers can alert; the next run retries the failed legs. `ConversionLocked` is dispatched inside that same transaction, so a listener failure (including creator-postback enqueueing) also rolls the leg back to pending instead of leaving a committed locked leg whose notification was lost; the creator-postback job itself is dispatched after commit. `GenerateMerchantStatement` throws `InvalidArgumentException` when no billable legs exist for the site, currency and period instead of minting an empty statement; the statements command skips such groups.

`CreatorCommercialSummaryQuery` processes roots in keyset-paginated chunks of 500 ordered by `(occurred_at, id)` (children and manual payments are loaded per chunk), so `for()`, `breakdown()` and the period totals in `statementForPeriod()` aggregate without materializing the affiliate's lifetime ledger and without offset shifts when roots are inserted behind the cursor during the read; `obligations()` still returns one reconciliation per root by contract. Per-obligation AffiliateLedger evidence is still attested per root through `CreatorPayoutEvidenceReader` — its query count is proportional to AffiliateLedger roots in the read, which the per-obligation evidence contract does not batch. Offer metrics count clicks from timestamped human `LinkClick` rows inside the reporting window, matching the windowed conversions, revenue and payout they are divided into; the lifetime `clicks` counter on `AffiliateOfferLink` has no timestamps and is not windowed or prorated.

### Postbacks

| Action | Signature |
|---|---|
| `ConfigureCreatorPostback` | `execute(string $affiliateId, array $data): CreatorPostbackEndpoint` |
| `DeleteCreatorPostback` | `execute(string $endpointId): void` |
| `EnqueueCreatorPostbacks` | `execute(NetworkLegSnapshot $leg, PostbackEventType $eventType): int` |
| `DeliverCreatorPostback` | `execute(string $deliveryId): CreatorPostbackDelivery` |

## Queries

| Query | Method |
|---|---|
| `OfferDiscoveryQuery` | `execute(OfferDiscoveryFilter $filter): OfferDiscoveryPage` |
| `OfferMetricsQuery` | `forOffer(OfferRecord $offer, int $windowDays = 30): OfferPerformanceMetrics`; `batch(array $offers, int $windowDays = 30): array<string, OfferPerformanceMetrics>` |
| `CreatorCommercialSummaryQuery` | `for(string $affiliateId): array<string, CreatorCommercialSummary>` |
| `LedgerReconciliationQuery` | `reconcileLink(string $linkId): array`; `reconcileOffer(string $offerId): array`; `computeCounters(string $linkId): array` |
| `MerchantReceivablesQuery` | `execute(): array` |
| `ResolveLegOwnerQuery` | `forLeg(NetworkConversionLeg $leg): ?Model` |
| `ApplicationStatusQuery` | `isApprovedForOffer`, `isApprovedForOfferUnscoped`, `hasAppliedForOffer`, `applicationStatusForOffer`, `applicationStatusMap`, `approvedOfferIds`, `activeAgreementFor`, `averageApprovalHoursForOffer`, `averageApprovalHoursForOffers` |
| `ApplyToOffer` reads through `CatalogApi`/`SitesApi` — no direct model queries |
| `CreativePayloadQuery` | `execute(string $creativeId, string $linkId): array` |
| `LinkStatsQuery` | `execute(string $linkId): array` |
| `ResolveOfferCouponQuery` | `forSite(string $siteId, string $code, ?CarbonImmutable $at = null): ?AffiliateOfferCoupon` |
| `ResolveOfferLinkQuery` | `byIdUnscoped(string $linkId)`, `bySlug(string $slug)`, `bySlugUnscoped(string $slug, bool $requireActive = false)` |
| `EvaluateActivePromotion` | `evaluate(OfferRecord $offer, CarbonImmutable $at): ?array` |
| `EvaluateOfferRestrictions` | `evaluate(OfferRecord $offer, RestrictionContext $context): ?string` |
| `ResolvePublicOfferQuery` | `find(string $offerId): ?AffiliateOffer` |
| `SiteLookupQuery` | `findById`, `findByIdUnscoped`, `findByIdOrDomainUnscoped` |

## Feature APIs

Sibling features and host code read through these read-only APIs.

```php
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
```

### SitesApi
`findById(string): ?SiteRecord`, `findByIdUnscoped(string): ?SiteRecord`,
`findByIdOrDomainUnscoped(string): ?SiteRecord`, `isVerified(string): bool`,
`matchesCatalogToken(string $siteId, ?string $token): bool`,
`recordSyncStatus(string $siteId, SiteSyncStatus $status): void`,
`adjustPrepaidBalance(string $siteId, int $deltaMinor): int`.

### CatalogApi
`findOfferUnscoped(string): ?OfferRecord`, `findCreativeUnscoped(string): ?CreativeRecord`,
`findPublicOffer(string): ?OfferRecord`, `wasOfferActiveAt(string, CarbonImmutable): bool`,
`evaluateRestrictions(OfferRecord, RestrictionContext): ?string`,
`evaluateActivePromotion(OfferRecord, CarbonImmutable): ?array`,
`deleteOffersForSite(string): void`, `fallbackUrlForOffer(string): ?string`.

### EnrollmentApi
`isApprovedForOffer(string, string): bool`, `isApprovedForOfferUnscoped(...)`,
`hasAppliedForOffer(...)`, `applicationStatusForOffer(...): ?ApplicationStatus`,
`applicationStatusMap(string $affiliateId, array $offerIds): array`,
`approvedOfferIds(string $affiliateId, int $limit = 500): array`,
`activeAgreementFor(string $offerId, string $affiliateId, ?CarbonImmutable $at = null): ?AgreementTerms`,
`deleteForOffer(string): void`, `averageApprovalHoursForOffer(string, CarbonImmutable): ?float`,
`averageApprovalHoursForOffers(list<string>, CarbonImmutable): array`.

### AttributionApi
`findLinkByIdUnscoped(string): ?OfferLinkRecord`, `resolveLinkBySlug(string): ?OfferLinkRecord`,
`findLinkBySlugUnscoped(string, bool $requireActive = false): ?OfferLinkRecord`,
`resolveCouponForSite(string $siteId, string $code, ?CarbonImmutable $at = null): ?OfferCouponRecord`,
`recordLinkCounters(string, int, int = 1): void`, `setLinkCounters(string, int, int): void`,
`linkStats(string): array`, `offerLinkIds(string): array`,
`offerLinkTotals(array): array`, `offerLinkClicksSince(array, CarbonImmutable): array`,
`deleteForOffer(string): void`.

### LedgerApi
`isOfferCapped(string $offerId, ?string $affiliateId = null, int $proposedPayoutMinor = 0): ?string`,
`findLegByIdempotencyKeyUnscoped(string): ?NetworkLegSnapshot`,
`findLegByLinkOrCouponUnscoped(...)` (coupon lookups require the merchant site), `offerConversionMetrics(array $offerIds, CarbonImmutable $since): array`.

### PostbacksApi
`endpointsFor(string $affiliateId, ?string $offerId, PostbackEventType $eventType): array`,
`deliveryStatus(string $deliveryId): ?array`.

## Contracts (pure seams)

| Contract | Methods |
|---|---|
| `AffiliateIdentityResolver` | `find(string): ?NetworkAffiliate`, `findAccessible(string): ?NetworkAffiliate`, `lockForWrite(string): void`, `requiresMerchantProfile(): bool`, `hasMerchantProfile(string): bool` |
| `NetworkLedger` | `post(NetworkConversionDraft): ?NetworkPostedConversion`, `findPosted(siteId, externalReference, eventType): ?NetworkPostedConversion`, `voidPosting(siteId, externalReference, reason, eventType): ?NetworkPostedConversion`, `adjustPosting(siteId, externalReference, adjustmentReference, deltaRevenueMinor, deltaCommissionMinor, reason, eventType): ?NetworkPostedConversion`, `rowsForLink(string): array`, `postingsForExternalReference(string): array` |
| `Fulfillment` | `fulfillsAutomatically(PayoutOperator): bool`, `fulfill(NetworkLegSnapshot, ?string $reference = null): FulfillmentResult` |
| `CatalogReader` | `snapshot(SiteCatalogEndpoint, string $programId): array`, `programIds(SiteCatalogEndpoint): array` |
| `DnsResolver` | `getTxtRecords(string $hostname): array` |
| `SiteContentClient` | `fetch(string $domain, string $path): ?string` |
| `SiteVerificationStrategy` | `methodKey()`, `label()`, `verify(SiteVerificationTarget): bool`, `getInstructions(SiteVerificationTarget): array` |
| `CreatorPostbackTransport` | `send(string $method, string $url, array $headers = [], ?array $body = null): CreatorPostbackResponse` |
| `NotificationDispatcher` | `dispatchToUser(...)`, `dispatchToOwner(...)` |

## Drivers

- `Drivers/Affiliates\{AffiliatesIdentityDriver, AffiliatesLedgerDriver, AffiliatesCatalogDriver, AffiliateLedgerFulfillmentDriver}` — bound when the affiliates engine is active.
- `Drivers/UserKeyIdentityDriver` — explicit standalone identity adapter (stable `creator-{hash}` handles).
- `Drivers/HttpCreatorPostbackDriver` — SSRF-guarded outbound creator callbacks.
- `Drivers/HttpSiteContentDriver`, `Drivers/NativeDnsDriver`, `Drivers/RemoteCatalogHttpDriver` — verification and catalog HTTP/DNS.
- `Drivers/HostManualFulfillmentDriver`, `Drivers/CommunicationsNotificationDriver` — standalone fulfillment and optional notifications.

## Events (pure DTO payloads)

All events are immutable `final readonly` classes carrying scalars/DTOs — never
Eloquent models. They are safe to queue.

| Event | Payload |
|---|---|
| `OfferCreated` / `OfferUpdated` | `offerId, siteId, name, slug, status, occurredAt, ownerType?, ownerId?` |
| `OfferInvitationCreated` | `invitationId, offerId, affiliateId?, token` |
| `ApplicationSubmitted` / `ApplicationApproved` | `applicationId, offerId, offerName, siteId, affiliateId, status, occurredAt, ownerType?, ownerId?` |
| `NetworkConversionRecorded` | `NetworkLegSnapshot $leg, int $counterRevenueMinor, ?string $currency, ?string $ownerType, string\|int\|null $ownerId` |
| `ConversionLocked` | `NetworkLegSnapshot $leg` |
| `ConversionReversed` | `NetworkLegSnapshot $originalLeg, NetworkLegSnapshot $reversalLeg, string $reason` |
| `ConversionAdjusted` | `NetworkLegSnapshot $originalLeg, NetworkLegSnapshot $adjustmentLeg, string $reason` |
| `MerchantStatementIssued` | `MerchantStatementSummary $statement` |

> **warning**
> Do not add `InteractsWithSockets` (or any stateful trait) to these events —
> they are `final readonly` and cannot carry mutable properties.

## Notifications

`Notifications\{ApplicationSubmittedNotification, ApplicationApprovedNotification, NetworkConversionNotification}`
are dispatched through `NotificationDispatcher` when
`aiarmada/communications` is installed and `notifications.enabled` is true.

## DTOs

`Data\*` ships 11 backed enums (`ApplicationStatus`, `CreativeType`, `LegStatus`,
`OfferSource`, `OfferStatus`, `OfferVisibility`, `PostbackDeliveryStatus`,
`PostbackEventType`, `SettlementStatus`, `SiteStatus`, `SiteSyncStatus`) plus
`final readonly` DTOs: `NetworkAffiliate`, `NetworkConversionDraft` (required merchant site ID and separate tracking reference),
`NetworkLegSnapshot`, `NetworkPostedConversion`, `CreatorCommercialSummary`, `CreatorPostbackResponse`, `FulfillmentReceipt`,
`FulfillmentResult`, `MerchantStatementSummary`, `NotificationPayload`,
`OfferDiscoveryFilter`, `OfferPerformanceMetrics`, `RestrictionContext`,
`SiteCatalogEndpoint`, `SiteVerificationTarget`.

## Breaking changes from the flat layout

| Before | After |
|---|---|
| `Actions\RecordNetworkConversion::run($link, ...)` | `Features\Ledger\Actions\RecordNetworkConversion::execute(string $offerId, string $affiliateId, ...)` |
| `Services\NetworkLedgerReconciliationService` | `Features\Ledger\Queries\LedgerReconciliationQuery` and `ReconcileOfferLedger` |
| `Enums\{OfferStatus,SiteStatus,…}` | `Data\{OfferStatus,SiteStatus,…}` |
| `Models\*` | `Features\<Feature>\Models\*` |
| `Strategies\*` | `Features\Sites\Extensions\*` implementing `Contracts\SiteVerificationStrategy` |
| `Adapters\Affiliates\*` | `Drivers\Affiliates\*` |
| `Support\*` | `Platform\*` (e.g. `DomainHostValidator`, `QueryParameters`, `ScopesByBelongsToOwner`) |
| `Http\Controllers\*`, `Listeners\*`, `Console\Commands\*` | `Features\<Feature>\EntryPoints\{Http,Listeners,Console}\*` |

There are no aliases or compatibility shims. Update imports directly.

`ProposeOfferAgreement` serializes concurrent submissions on the owning offer row, including when no active deal exists. The offer and deal must share the same database connection. Existing dated deal records are not collapsed or constrained by a new uniqueness policy.

Payout operator is an explicit offer setting (`host-manual` or `affiliate-ledger`), copied onto each financial leg and inherited by adjustments and reversals. Changing an offer affects new obligations only. Local managed catalog sync selects `affiliate-ledger`; external catalog sync selects `host-manual`. Merely enabling the Affiliates integration does not change an existing obligation's operator. A selected but unavailable ledger fails closed. Fulfillment receipts record a handoff or operator evidence, not independent confirmation of cash payment.


### Independent merchant payment confirmation

The host binds `MerchantPaymentVerifier` to a trusted payment-provider or reconciliation implementation. A reference entered by an operator is only a lookup key, never proof of payment. Verified receipts can be partial; each provider transaction is allocated once, and the statement becomes paid only when the immutable receipt total equals the amount due. The verifier must return a confirmed `VerifiedMerchantPayment` from an independent source; a missing verifier, unavailable evidence, mismatched amount, currency, merchant or statement, future confirmation, or reused provider transaction fails closed. The confirmation identity is unique across statements. A paid status alone does not unlock pay-when-paid creator fulfillment. The Filament verify-payment action is available only when the verifier is bound. No payment provider is enabled by default. Zero/negative net statements require a separate credit/noncash reconciliation policy; they are not cash payments.
