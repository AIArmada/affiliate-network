---
title: Merchant Self-Service
---

# Merchant Self-Service

Merchants onboard themselves; the network team approves them. The rule is
absolute: **nothing about an unverified site is marketplace-visible.**

## Lifecycle

1. `RegisterSite` creates the site as `pending`, owned by the registering
   user/tenant. Re-registering a domain the same owner had `rejected` resubmits
   it for review; any other duplicate is refused.
2. The network verifies the domain with DNS, meta-tag, or file verification.
   `AffiliateSite::isVerified()` requires both `status = verified` **and** a
   `verified_at` timestamp.
3. Verified merchants submit offers via `SubmitOffer`, which always lands as a
   `draft`. Publishing stays an explicit operator decision.
4. Operators attach settlement settings and run statements as orders settle.

```php
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RegisterSite;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SubmitOffer;

$site = app(RegisterSite::class)->execute($owner, [
    'name' => 'My Store',
    'domain' => 'mystore.com',
]);

$siteRecord = app(SitesApi::class)->findById((string) $site->getKey());

$offer = app(SubmitOffer::class)->execute($siteRecord, [
    'name' => 'Spring campaign',
    'rate_base_bp' => 1000,
    'requires_approval' => true,
]);
```

## Domain verification

```php
use AIArmada\AffiliateNetwork\Features\Sites\Actions\GenerateVerificationToken;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\VerifySiteByStrategy;

$token = app(GenerateVerificationToken::class)->execute($site);

$instructions = app(VerifySiteByStrategy::class)->getInstructions($site, 'dns');
// ['title' => 'DNS TXT Record', 'record_type' => 'TXT', 'record_value' => 'affiliatenetwork-verify-…', ...]

$verified = app(VerifySiteByStrategy::class)->execute($site, 'dns');
```

| Method | Placement |
|---|---|
| `dns` | TXT record on the domain |
| `meta_tag` | `<meta name="affiliate-network-verify" content="…">` in `<head>` |
| `file` | `https://domain/.well-known/affiliate-network-verify.txt` containing the token |

Methods come from the `SiteVerificationStrategy::class` container tag. Unknown
methods throw; a failed check throws (it does not silently return `false`).

Changed domains reset a verified site to `pending`, clear `verified_at`, and
mint a fresh verification token.

## Catalog token issuance and rotation

The catalog token is the shared secret for catalog pulls **and** merchant
postbacks. It is stored encrypted and shown plaintext only once.

```php
use AIArmada\AffiliateNetwork\Features\Sites\Actions\IssueCatalogToken;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RotateCatalogToken;

$token = app(IssueCatalogToken::class)->execute($site);     // first issue
$fresh = app(RotateCatalogToken::class)->execute($site);    // rotate; previous dies immediately
```

`AffiliateSite::matchesCatalogToken(?string $token)` performs the constant-time,
fail-closed comparison used by every merchant endpoint.

## Catalog sync

Merchants with a remote catalog set `catalog_url` + `catalog_token_encrypted`
and sync through `SyncSiteOffers`:

```php
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncSiteOffers;

$result = app(SyncSiteOffers::class)->sync($siteRecord, $programId);
$result = app(SyncSiteOffers::class)->syncAll($siteRecord);
```

An empty `catalog_url` means an owned, shared-DB site that reads the engine
catalog directly. Sync status lands on `sync_status` (`never`, `ok`, `partial`,
`failed`) and `last_synced_at`. Managed catalog synchronization retains canonical Affiliates commission authority; external programs retain their own authorized outcome terms.

## Settlement and locking configuration

Merchants (or operators acting for them) configure settlement on the site:

```php
$site = app(\AIArmada\AffiliateNetwork\Features\Sites\Actions\UpdateSite::class)->execute($site, [
    'default_locking_days' => 30,             // offer.locking_days wins when set
    'require_settled_for_payout' => true,     // pay only after statement settlement
    'monthly_spend_cap_minor' => 200_000,     // null = no monthly cap
    'exposure_limit_minor' => 1_000_000,      // postpaid exposed obligation cap; null = uncapped
]);
```

- `default_locking_days` — the fallback lock window; `offer.locking_days` overrides it, then `locking.default_days`.
- `require_settled_for_payout` — the pay-when-paid gate. When true, `RecordMerchantPayment` fulfils attached legs only after verified receipts fully settle the statement and automatic conversion fulfillment is skipped.
- `prepaid_balance_minor` — read-only funded balance. It is established only by verified deposits (`RecordMerchantFundingDeposit`) and debited/credited only by conversion reservations, adjustments and reversals against frozen per-reservation funded amounts. Direct site edits cannot set the balance or funding currency; the funding currency is established by the first verified deposit. A null balance means postpaid (no prepaid cap).
- `monthly_spend_cap_minor` — blocks new commissions once the site's month-to-date spend is reached.
- `budget_currency` — read-only funding currency established by the first verified deposit; also the fallback pricing currency when an offer has none.

Fund the prepaid balance only with independently verified evidence:

```php
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantFundingDeposit;

$movement = app(RecordMerchantFundingDeposit::class)->execute($siteId, 'BANK-REF');
```

## Statement lifecycle

```php
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantPayment;

$statement = app(GenerateMerchantStatement::class)->execute(
    $siteId, 'USD', $periodStart, $periodEnd,
); // draft

$statement = app(IssueMerchantStatement::class)->execute((string) $statement->getKey());
$statement = app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'BANK-REF');
// Void only an eligible unpaid, unallocated statement, not this paid statement.
```

| Status | Meaning | Allowed next |
|---|---|---|
| `draft` | Aggregated legs, not sent | issue, void |
| `issued` | Sent, `due_at` stamped; verified partial receipts allowed | record verified payment; void only without receipts |
| `paid` | Fully cash-settled by immutable verified receipts | terminal |
| `credit_settled` | Settled through authorized credit allocation, not a cash-payment claim | terminal |
| `void` | Cancelled, legs detached | terminal |

Eligible posted, unbilled commercial obligations, including signed companions, attach to a statement. Scheduled generation recovers eligible prior-period unbilled obligations; explicitly requested periods keep their date bounds. Issuing stamps `issued_at` and `due_at` (`statements.due_days`). Void requires an eligible statement without verified receipt or credit allocations. Independent `MerchantCreditAuthorization` is required for credit allocation; noncash settlement does not satisfy the cash-gated creator fulfillment requirement.

## Enforcement

Every marketplace-visible transition re-checks `isVerified()`; suspension cuts a
merchant off immediately without touching their data:

| Surface | Unverified-site behavior |
|---|---|
| Offer publish (`CreateOffer`/`UpdateOffer`, admin Activate) | Refused |
| Public listings (`whereSiteVerified` scope) | Excluded |
| Applications (`ApplyToOffer`) | Not found |
| Approvals (`ApproveApplication`) | Refused |
| Link creation + redirects | Refused / `410` |
| Merchant postbacks | `403` |

## Merchant capabilities

Verified merchants manage their slice through the Filament resources
(`AffiliateSiteResource`, `AffiliateOfferResource`,
`AffiliateOfferApplicationResource`), which are owner-scoped through their
relationships: site settings and tokens, offer drafts, the
`requires_approval` toggle, application review for their own offers, per-offer
stats, and postback integration settings (catalog URL + token).

> **warning**
> There is no merchant-facing portal in this package.
> `aiarmada/filament-affiliates` ships the *affiliate*-facing `Portal*` pages —
> a different actor from a network merchant. The admin-only
> `MerchantStatementResource` is not a merchant surface.

### Funding corrections

A verified deposit activates prepaid funding for subsequent obligations; it does not retroactively fund existing postpaid obligations. Positive corrections reserve new funding according to the current funding mode. Negative corrections reduce unfunded exposure first and release prepaid funds only when the corrected net obligation is smaller than the remaining amount actually funded. The original reservation and signed movements are retained, and a full reversal returns only the remaining net prepaid funding. Replayed corrections or reversals cannot create additional prepaid credits.
