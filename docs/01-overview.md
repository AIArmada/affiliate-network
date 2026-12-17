---
title: Overview
---

# Affiliate Network Package

## Purpose

`aiarmada/affiliate-network` is a standalone multi-merchant affiliate
marketplace: merchant sites, offers, creator enrollment, tracking links, an
append-only conversion ledger, merchant settlement statements, and outbound
creator postbacks. It never requires `aiarmada/affiliates`. Explicitly enable
`integrations.affiliates.enabled` to bind the installed engine's identity,
ledger, fulfillment and catalog adapters. The optional integration decorates
the engine's order commission registration; Affiliates itself does not detect
or depend on Network. Local checkout requires explicit integration.

Managed offers use explicitly delegated canonical program membership and
scoped promotion issuance; external offers retain independent commercial
enrollment. The Network API takes participant identifiers rather than
requiring Affiliates models. Feature-local writes use their native Dune
feature and public API contracts.

## What this package owns

- Merchant sites, domain verification, catalog tokens, and settlement settings
- Offers, categories, creatives, invitations, custom deals, coupons, and tracking links
- Applications and enrollment state
- The append-only network conversion ledger (legs, caps, adjustments, reversals, locking)
- Merchant statements and receivables
- Outbound creator S2S postback delivery
- Marketplace discovery and per-offer metrics

## What this package does not own

- Core merchant attribution, commissions, payouts, or fraud models — those stay in `aiarmada/affiliates`
- Public redirect routing — served by `aiarmada/links` (`GET /go/{slug}`)
- Filament marketplace/admin surfaces — owned by `aiarmada/filament-affiliate-network`
- Checkout, cart, or order persistence beyond its integration hooks

## Related packages

- [`aiarmada/affiliates`](../../affiliates/docs/01-overview.md) — optional: identity, merchant ledger, fulfillment, catalog snapshots
- [`aiarmada/filament-affiliate-network`](../../filament-affiliate-network/docs/01-overview.md) — Filament admin adapter
- [`aiarmada/links`](../../links/docs/01-overview.md) — tracked public redirects
- [`aiarmada/checkout`](../../checkout/docs/01-overview.md) — optional conversion recording bridge
- [`aiarmada/commerce-support`](../../commerce-support/docs/01-overview.md) — owner scoping, money helpers, HTTP guards

## Architecture (Modular Laravel Dune)

```
affiliate-network/
├── config/affiliate-network.php
├── database/{factories,migrations}/
├── resources/boost/{guidelines,skills}/     # downstream Laravel Boost assets
└── src/
    ├── AffiliateNetworkServiceProvider.php  # loads feature catalog + extensions
    ├── Platform/                            # owner scoping and domain guards
    │   ├── ScopesByBelongsToOwner.php
    │   ├── DomainHostValidator.php
    │   └── ...
    ├── Contracts/                           # pure driver/seam interfaces
    ├── Data/                                # 11 enums + immutable DTOs
    ├── Drivers/                             # affiliates adapters, HTTP, DNS
    ├── Events/  Exceptions/  Notifications/
    └── Features/
        ├── Sites/        # site lifecycle, verification, tokens, prepaid balance
        ├── Catalog/      # offers, categories, creatives, catalog sync, discovery
        ├── Enrollment/   # applications, invitations, deals
        ├── Attribution/  # links, coupons, click counters
        ├── Ledger/       # conversion legs, caps, locking, statements, HTTP + listeners
        └── Postbacks/    # creator endpoint config + delivery
```

Each feature declares its owned tables (`table:…`) in the development-time
`feature.json` manifest. Native feature service providers register bindings and boot hooks.
Sibling features use the owning feature's declared public contracts.
The monorepo root's `vendor/bin/dune architecture` enforces those boundaries mechanically.

### The six features

| Feature | Owns | Key surfaces |
|---|---|---|
| **Sites** | `affiliate_network_sites` | `CreateSite`, `RegisterSite`, `VerifySiteByStrategy`, `IssueCatalogToken`, `AdjustMerchantPrepaidBalance`, `SitesApi` |
| **Catalog** | `affiliate_network_{offers,offer_categories,offer_creatives}` | `CreateOffer`, `UpdateOffer`, `PublishOffer`, `SyncSiteOffers`, `OfferDiscoveryQuery`, `OfferMetricsQuery`, `CatalogApi` |
| **Enrollment** | `affiliate_network_{offer_applications,offer_invitations,offer_agreements}` | `ApplyToOffer`, `ApproveApplication`, `InviteAffiliateToOffer`, `ProposeOfferAgreement`, `EnrollmentApi` |
| **Attribution** | `affiliate_network_{offer_links,offer_coupons}` | `CreateOfferLink`, `CreateCreativeLink`, `AssignOfferCoupon`, `AttributionApi` |
| **Ledger** | `affiliate_network_{conversion_legs,merchant_statements}` | `RecordNetworkConversion`, `PostConversionLeg`, `LockMaturedLegs`, `GenerateMerchantStatement`, `CreatorCommercialSummaryQuery`, `RecordMerchantFundingDeposit`, `ReserveConversionFunding`, `RunSiteIntegrationHealth`, `HandleMerchantTestEvent`, `LedgerApi` |
| **Postbacks** | `affiliate_network_{creator_postbacks,postback_deliveries}` | `ConfigureCreatorPostback`, `EnqueueCreatorPostbacks`, `DeliverCreatorPostback`, `PostbacksApi` |

### The thirteen models

`Features\Sites\Models\AffiliateSite` ·
`Features\Catalog\Models\{AffiliateOffer, AffiliateOfferCategory, AffiliateOfferCreative}` ·
`Features\Enrollment\Models\{AffiliateOfferApplication, AffiliateOfferInvitation, AffiliateOfferAgreement}` ·
`Features\Attribution\Models\{AffiliateOfferLink, AffiliateOfferCoupon}` ·
`Features\Ledger\Models\{NetworkConversionLeg, MerchantStatement}` ·
`Features\Postbacks\Models\{CreatorPostbackEndpoint, CreatorPostbackDelivery}`

## The nine marketplace capabilities

1. **Validation locking window** — `Offer::locking_days`, `Site::default_locking_days`, or `locking.default_days` turn a posted conversion into a pending leg with a `locks_at` deadline; `LockMaturedLegs` matures it.
2. **Merchant statements & prepaid/spend caps** — period statements (`GenerateMerchantStatement` → `IssueMerchantStatement` → `RecordMerchantPayment`/`VoidMerchantStatement`) plus `Site::prepaid_balance_minor` and `monthly_spend_cap_minor`.
3. **Private/unlisted invitations & per-affiliate deals** — `InviteAffiliateToOffer` issues tokens; `ProposeOfferAgreement` creates an authorized commercial agreement proposal; accepted agreements carry their approved terms. Managed offers reject Network-side rate, volume-tier and currency overrides: configure these in the canonical affiliate program. External offers may use separately authorized commercial rates and fees.
4. **Linkless promo coupons** — `AssignOfferCoupon` produces site-unique codes resolved by `AttributionApi::resolveCouponForSite` and attributed through `coupon_code`.
5. **Outbound creator S2S postbacks & sub IDs** — `ConfigureCreatorPostback` + `EnqueueCreatorPostbacks` deliver signed events with `sub1`/`sub2`/`sub3`.
6. **Offer caps & smart fallback redirects** — `CheckOfferCaps` enforces daily/monthly/total/per-affiliate/payout caps; the link gate falls back to `offer.fallback_url`, `offer.fallback_offer_id`, or `links.default_fallback_url`.
7. **Partial refund adjustments & multi-event CPA** — `AdjustConversionLeg` records companion legs using the originally accepted canonical program commission schedule for managed offers, with source correction evidence when required. External adjustments require the merchant's corrected commission total and evidence reference. External commercial event rates can describe distinct `signup`/`lead`/`purchase` terms; managed pricing remains engine-owned.
8. **Marketplace discovery & metrics** — `OfferDiscoveryQuery` filters/sorts public offers; `OfferMetricsQuery` returns `OfferPerformanceMetrics`.
9. **Enforced restrictions & active promotions** — `restrictions` (country/channel/device/order) and `active_promotions` evaluated at posting and enforced on redirect.

## Database schema

All tables share the configurable `database.table_prefix` (`affiliate_network_`).

| Table | Owner | Purpose |
|---|---|---|
| `affiliate_network_sites` | Sites (direct owner) | Merchant domains, verification, tokens, settlement caps |
| `affiliate_network_offer_categories` | Catalog (direct owner) | Hierarchical categories |
| `affiliate_network_offers` | Catalog (`offer.site`) | Offers, rates, caps, promotions, restrictions |
| `affiliate_network_offer_creatives` | Catalog (`offer.site`) | Banners, text, email, HTML, video, docs |
| `affiliate_network_offer_applications` | Enrollment (`affiliate`) | Creator applications and review state |
| `affiliate_network_offer_invitations` | Enrollment (`offer.site`) | Tokenized private/unlisted invitations |
| `affiliate_network_offer_agreements` | Enrollment (`offer.site`) | Authorized per-creator commercial agreements; managed program rates remain engine-owned |
| `affiliate_network_offer_coupons` | Attribution (`offer.site`) | Affiliate-assigned promo codes |
| `affiliate_network_offer_links` | Attribution (`affiliate`) | Tracking links + click/conversion counters |
| `affiliate_network_conversion_legs` | Ledger (`affiliate`, fallback `offer.site`) | Append-only money legs, adjustments, reversals |
| `affiliate_network_creator_postbacks` | Postbacks | Creator webhook endpoint configuration |
| `affiliate_network_postback_deliveries` | Postbacks | Per-event delivery attempts |
| `affiliate_network_merchant_statements` | Ledger (direct owner) | Settlement statements per site/currency/period |

## Discovery, enrollment, and conversion boundaries

`affiliate-network` owns discovery and the network money books.
`affiliates` owns merchant-local execution. The explicit managed integration coordinates verified attribution, canonical
commission calculation, commercial acceptance and fulfillment. Each event has
one winning financial route; each obligation retains its accepted payout
operator.

- Conversion precedence is split: the network records link/coupon attribution
  and network legs; the engine records merchant commission and payout state.
- `RecordNetworkConversion` requires a non-empty `externalReference` and is
  idempotent on `(site, external_reference, event_type)`; conflicting promotion or source terms are rejected.
- Managed catalog sync derives program commission terms from Affiliates. External offers retain their separately authorized commercial terms; operator edits cannot replace the canonical managed commission authority.

## Requirements

- PHP 8.6+
- Laravel 13+
- `aiarmada/commerce-support` (owner scoping, money, HTTP guards)
- `aiarmada/links` (public tracked redirects)
- Spatie Media Library v11 (creative assets)
- `aiarmada/affiliates` (optional; engine identity/ledger/fulfillment/catalog)

## Read next

- [Installation](02-installation.md)
- [Configuration](03-configuration.md)
- [Usage](04-usage.md)
- [Models](05-models.md)
- [Services](06-services.md)
- [Multi-tenancy](07-multi-tenancy.md)
- [API reference](08-api-reference.md)
- [Testing and factories](09-testing-factories.md)
- [Merchant postbacks](10-merchant-postbacks.md)
- [Merchant self-service](11-merchant-self-service.md)
- [Troubleshooting](99-troubleshooting.md)
- [Filament Affiliate Network overview](../../filament-affiliate-network/docs/01-overview.md)


## Commercial integrity extensions (N1-N5)

- **Catalog sync integrity:** paginated `CatalogReader` pages, incomplete checkpoints, authoritative archive/restore, destination health checks, stale tracking and material change events.
- **Versioned commercial agreements:** immutable `AffiliateOfferAgreement` versions with bilateral actor authorization, effective windows, renewal, termination and leg snapshots.
- **Merchant funding controls:** verified deposit evidence, funding movements/reservations, prepaid reservations with consumption/release, postpaid exposure limits, overdue aging summary and funding alerts.
- **Creator earnings reconciliation:** `CreatorCommercialSummaryQuery` exposes ledger-fulfilled vs verified-paid amounts, outstanding/partial/unmatched/duplicate indicators, obligation drill-down, merchant/offer/operator breakdown and periodic statements.
- **Integration health:** isolated internal self-test and authenticated merchant test-event semantics (conversion/refund/dedup previews) persisted as non-genuine test signals with failed-request and inactivity monitoring.
