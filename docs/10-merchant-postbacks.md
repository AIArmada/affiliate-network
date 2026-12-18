---
title: Merchant Postbacks
---

# Merchant Postbacks

Remote merchants (separate apps/databases) report paid orders to the network
over HTTP, and the network delivers signed events to creators. Both directions
are covered here.

## Merge fields: link vs coupon attribution

Every merchant endpoint accepts **either** a `link_code` **or** a
`coupon_code` (`required_without` each other). Linkless conversion is a
first-class path: a creator-assigned promo coupon drives attribution with no
click. Managed programs require independent redemption evidence; the coupon string alone is not proof of an eligible transaction. A managed offer can issue a time-limited opaque one-time pass through `AssignOfferCoupon::issuePass()`, which delegates issuance to Affiliates. Encode the returned promotion token in a QR or other channel. Send that token as `coupon_code` with independently verified redemption and source-event evidence. The canonical code row claims exactly one event/redemption pair, and canonical conversion posting is reserved to one idempotency key. An issuance or scan is not a payable conversion. Standalone Network does not generate managed passes.

## Enable the merchant endpoints

```php
// config/affiliate-network.php
'postbacks' => [
    'enabled' => env('AFFILIATE_NETWORK_POSTBACKS_ENABLED', false),
    'prefix' => env('AFFILIATE_NETWORK_POSTBACKS_PREFIX', 'api/affiliate-network'),
    'middleware' => ['api', 'throttle:60,1'],
],
```

Routes (registered only when enabled):

| Method | Path | Route name |
|---|---|---|
| `POST` | `{prefix}/conversions` | `affiliate-network.conversions.report` |
| `POST` | `{prefix}/conversions/void` | `affiliate-network.conversions.void` |
| `POST` | `{prefix}/conversions/adjust` | `affiliate-network.conversions.adjust` |

## Authentication

Bearer token: the site's **catalog token** — the same secret the network uses to
pull the merchant catalog, stored encrypted on the site.

```php
use AIArmada\AffiliateNetwork\Features\Sites\Actions\IssueCatalogToken;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RotateCatalogToken;

$plain = app(IssueCatalogToken::class)->execute($site);   // shown once
$new = app(RotateCatalogToken::class)->execute($site);    // previous dies immediately
```

Each request is authenticated with `$sites->matchesCatalogToken($site->id, $request->bearerToken())`
(constant-time, fail-closed). Unknown/incorrect token → `401`; unverified site →
`403`.

## `POST /conversions`

```json
{
  "site": "merchant.example",
  "link_code": "a1b2c3d4e5f60001",
  "external_reference": "ORDER-1001",
  "revenue_minor": 89900,
  "currency": "MYR",
  "commission_minor": 8990,
  "commission_currency": "MYR",
  "commission_evidence_reference": "MERCHANT-COMMISSION-1001",
  "event_type": "purchase",
  "sub_id": "blog-post-1",
  "sub_id_2": "sidebar",
  "sub_id_3": "banner-728x90",
  "country": "MY",
  "channel": "web",
  "device": "mobile",
  "engine_touch_at": "2026-10-17T08:55:00+08:00",
  "network_clicked_at": "2026-10-17T08:57:00+08:00",
  "occurred_at": "2026-10-17T09:10:00+08:00",
  "attribution_winner": "network",
  "attribution_decision_reason": "network_last_touch"
}
```

- For external programs, a network-winning conversion requires `commission_minor`, `commission_currency` and `commission_evidence_reference` from the authorized external commission operator. Site-token authentication establishes the submitting site, not independent verification of payment. Managed programs must omit these fields because Affiliates owns commission calculation.
- `site` accepts the site ID or domain.
- `link_code` / `coupon_code`: one is required.
- `event_type` defaults to `purchase`; it participates in the idempotency key,
  so `signup` and `purchase` for one order are distinct legs (multi-event CPA).
- `sub_id`/`sub_id_2`/`sub_id_3` ride onto the leg and outbound postbacks.
- `engine_touch_at` is required and nullable: send `null` when the merchant
  engine has no touch.
- `network_clicked_at` is required as the merchant's observed instant. For managed link attribution, also send `network_click_id` from the canonical redirect's `an_click` parameter. The network uses the persisted human click and validates its attribution window, rather than trusting the supplied time. Local checkout uses the same recorded click ID in its signed cart snapshot and persists that identity and occurrence on the conversion leg; a landing-page query alone is not sufficient managed attribution.
- For managed coupon attribution, send `redemption_reference`. The host must bind an independent Affiliates `PromotionRedemptionVerifier` which resolves the provider redemption, canonical code, site, program, affiliate, transaction reference, event type, amount, currency and occurrence times. No verifier is enabled by default. A provider redemption identity can be consumed only once; the original accepted event can be replayed with its original evidence reference. Where both a link and a coupon are supplied, both must resolve to the same target and both forms of evidence are required.
- `occurred_at` is required: the actual transaction instant, not the delivery time. Send the same instant on every retry. It must not precede either attribution touch.
- For every new managed remote conversion, the network host must bind the Affiliates `MerchantEventEvidenceVerifier` to an independently authenticated source. It resolves the exact site, commercial reference and event type, amount, currency, occurrence, recorded click ID and/or redemption reference, and the authoritative direct-engine touch (or independently verified absence). A site token, a click identifier and a merchant-supplied timestamp alone cannot establish this evidence. Missing or conflicting evidence returns `422`; no verifier is enabled by default. The provider namespace and provider event ID uniquely identify one source event; the durable root conversion rejects reuse across other commercial references. Historical exact replays of independently verified remote-only events reverify the independent source identity and immutable terms before returning the accepted decision. Native-order replays require a fresh independently verified correlation to the persisted local order UUID, and cannot override the local decision. A verified source classified as native cannot create a new remote obligation even before native attribution is completed; the endpoint returns `409` until an exact finalized native leg is available. Independently verified external-reference aliases may acknowledge that same leg. The Affiliates identity registry durably rejects changes to the provider event's native/remote classification and immutable evidence, even before a conversion exists. Equal reference strings or site credentials do not establish cross-ingress identity. Source verification is not confirmation of creator payment.
- For a managed offer with explicit Affiliates integration, the server delegates attribution to the canonical Affiliates policy. Merchant winner/reason fields are not authoritative. Standalone Network requires the external program's verified `attribution_winner` (`engine` or `network`) and `attribution_decision_reason`. The Network records the selected authority's result rather than calculating attribution itself. Both timestamps must parse; touches more than five minutes in the future are
  rejected (`422`).

The Affiliates program authority decides on the independently verified instants: the newer touch wins, an absent
engine touch gives the network the win, and an exact tie goes to the engine
(`>=`). An engine win records the leg as `superseded`; a network win records it
`posted`.

The link must belong to the authenticated site (`404` otherwise), the offer must
have been active at the network click time (`410` otherwise), and the conversion
target must resolve through the link or coupon (`404`).

### Success response

```json
{
  "ok": true,
  "duplicate": false,
  "network": { "clicks": 1250, "conversions": 45, "revenue": 267955, "currency": "MYR", "conversion_rate": 3.6, "revenue_per_click": 214.36 },
  "conversion": { "id": "…", "external_reference": "ORDER-1001", "status": "posted" },
  "decision": {
    "attribution_winner": "network",
    "attribution_decision_reason": "engine_unattributed"
  }
}
```

`network` is `null` for coupon-only conversions. `conversion` is the
`NetworkLegSnapshot` array.

### Decisions and idempotency

Reporting is idempotent on `(site, external_reference, event_type)`.
When fulfilled into merchant books, the canonical source reference is the link ID,
`coupon:<site-id>:<normalized-code>` for coupon-only conversions, or
`offer:<offer-id>` for direct offer conversions. Site-qualified coupon identity
prevents collisions between merchants using the same coupon code. The event type
is preserved across fulfillment and reversal.
Redeliveries return `duplicate: true` with the original conversion and decision.
A retry cannot change the winner even if it reports different touch times. Merchant site, external reference and event type identify the commercial event independently of the link or coupon. References and event types are trimmed before identification, and a whitespace-only event type uses the `purchase` default. Conflicting recorded terms (including amount, currency, promotional reference and `sub_id` values) return `409`. A genuine duplicate redelivery also re-drives creator postback enqueueing idempotently, so a crash after the original commit does not lose the delivery. Duplicate void and adjustment requests likewise re-drive only the creator-postback enqueue for the already-recorded companion leg; the full `ConversionReversed`/`ConversionAdjusted` events are not re-fired.

> **warning**
> Deployment prerequisite for canonicalized merchant identity: earlier releases stored untrimmed `external_reference`/`event_type` values and idempotency keys derived from them. This release does not backfill or dual-read those rows. Before deploying, verify no conversion legs carry untrimmed identity values (for example `SELECT COUNT(*) FROM affiliate_network_conversion_legs WHERE external_reference <> btrim(external_reference) OR event_type <> btrim(event_type)`, using your configured legs table) and reconcile any found out of band first; otherwise those historical events will not match canonical duplicate reports after deploy.
Reasons: `last_touch` (both touches present, engine won),
`network_last_touch` (network won on a later touch), `engine_unattributed`
(independent source confirms no engine attribution for managed offers, or the external authority reports no engine attribution).

Superseded legs remain in link conversion counters (matching local checkout
accounting) but never enter `CreatorCommercialSummaryQuery` and are never fulfilled.
Only posted legs may be fulfilled; a fulfillment receipt is not confirmation of payment.

## `POST /conversions/void`

Call when a reported order is refunded or voided on the merchant side.

```json
{
  "site": "merchant.example",
  "link_code": "a1b2c3d4e5f60001",
  "external_reference": "ORDER-1001",
  "event_type": "purchase",
  "reason": "customer_refund"
}
```

- `reason` is required as a key and may be `null`; `null`/empty records `refund`.
- A posted leg becomes `reversed` with its negated companion leg; creator
  balances and merchant postings update immediately.
- Idempotent: repeat calls return `duplicate: true` with the already-reversed
  leg. Voiding a `superseded` leg is a no-op acknowledgement.
- A `provisional` leg (owned by the shared checkout flow) returns `422`.
- Unknown reference returns `404`. Link expiry does not block voiding.

Response: `{"ok": true, "duplicate": false|true, "conversion": {...}}`.

## `POST /conversions/adjust`

Correct a previously reported conversion (partial refund, price fix).

```json
{
  "site": "merchant.example",
  "link_code": "a1b2c3d4e5f60001",
  "external_reference": "ORDER-1001",
  "event_type": "purchase",
  "adjustment_reference": "ADJ-1",
  "delta_revenue_minor": -1000,
  "new_revenue_minor": null,
  "new_commission_minor": 8890,
  "commission_evidence_reference": "MERCHANT-ADJ-1",
  "reason": "partial refund"
}
```

- Provide **either** `delta_revenue_minor` **or** `new_revenue_minor`
  (exactly one must be provided).
- Idempotent on the adjustment reference (`adj:{legId}:{reference}`). A replay
  must carry the same delta or absolute target. Absolute revenue is measured
  against the current net revenue, not the original gross amount.
- Only `pending` or `posted` original legs may be adjusted; companion legs and
  terminal legs return `422`.
- External adjustments require the authoritative new total commission and evidence reference; managed adjustments omit them and reprice the original accepted Affiliates schedule. The adjustment posts the difference in commission and contractual fee/payout, updates link counters, and adjusts site prepaid balance when one is set. The cumulative target cannot be negative. Fulfilled roots propagate signed adjustments to merchant books. On
  pay-when-paid sites, positive payout adjustments wait for their own paid
  statement, even when the root was already settled. Negative adjustments
  propagate without waiting for settlement when the posted root has sufficient
  net revenue and commission; otherwise they are retried when the prerequisite
  correction settles. Paying either statement first is supported. Merchant statements
  include signed unbilled adjustments without increasing the conversion count.
  Issued statement totals are historical; later corrections appear in a
  subsequent statement.
- Unknown conversion returns `404`.

Response: `{"ok": true, "conversion": {...}}`.

## `event_type` and multi-event CPA

`event_type` (default `purchase`) is part of the idempotency key and selects the
offer's `event_rates[event_type]` when present. This lets one order produce a
`signup` leg and a later `purchase` leg, each priced independently, without
colliding.

## Outbound creator S2S postbacks

Creators register endpoints; the network delivers signed callbacks for
`conversion.recorded`, `conversion.locked`, `conversion.reversed`, and
`conversion.adjusted`.

```php
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\ConfigureCreatorPostback;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;

$endpoint = app(ConfigureCreatorPostback::class)->execute($affiliateId, [
    'offer_id' => null,                 // null = all offers
    'url_template' => 'https://creator.app/hook?leg={leg_id}&ref={external_reference}&sub1={sub1}&event={event_type}',
    'http_method' => 'POST',            // GET | POST
    'events' => [
        PostbackEventType::ConversionRecorded->value,
        PostbackEventType::ConversionAdjusted->value,
    ],
    'signing_secret' => 'shared-secret',
    'is_active' => true,
]);
```

### Macros

`url_template` supports these tokens, each URL-encoded before substitution:

`{leg_id}`, `{offer_id}`, `{link_code}`, `{external_reference}`,
`{event_type}`, `{status}`, `{revenue_minor}`, `{commission_minor}`,
`{payout_minor}`, `{currency}`, `{sub1}`, `{sub2}`, `{sub3}`, `{coupon_code}`.

The template must be an HTTP(S) URL after substituting tokens with `x`.

### Signing

When `signing_secret` is set, each request carries:

```
X-Affiliate-Network-Signature: hash_hmac('sha256', $resolvedUrl, $secret)
```

Verify by recomputing the HMAC over the exact URL requested.

### Transport safety

Delivery uses `Drivers\HttpCreatorPostbackDriver`, which validates the URL
through `commerce-support`'s `PublicHttpUrlGuard` (HTTP/HTTPS only, public
DNS/IPs, no credentials/fragments), pins the resolved address, disables
redirects, applies the configured timeouts/retries, and caps the response body
(`http.max_response_bytes`). Delivery attempts and errors are stored on
`CreatorPostbackDelivery`; retries are queued (`creator_postbacks.queue`).

Each delivery attempt claims a short lease (`attempt_token`, `lease_expires_at`)
before the transport call and finalizes only while its token and lease still
match. Overlapping retries do not call the transport concurrently, and a stale
worker cannot overwrite a newer attempt. The transport call runs outside the
database transaction. Attempts are counted once per claimed send and stored
errors are sanitized; delivery is at-least-once from the network's perspective,
not an external exactly-once guarantee. A queued job that finds a live lease
dispatches a fresh delayed replacement job and deletes itself rather than
releasing in place, so lease contention never consumes the job's delivery tries
(`tries` equals `creator_postbacks.max_attempts`). Manual retry rechecks the
delivery under a row lock before reviving exhausted attempts, so it cannot
clear an attempt token or lease claimed concurrently; under a live lease it
returns the current status without resetting or sending. The maturity
scheduler (`affiliate-network:lock-matured`) also redrives stuck pending
deliveries: those never claimed 15 minutes after creation (the state left
behind if a process dies between transaction commit and the after-commit job
dispatch), those whose claim lease has expired without an outcome (crash
after claim, including a retry claim of a previously failed delivery — claims
canonically record `Pending`), nonterminal failed deliveries whose queue
retry was lost (attempts remaining, no live lease, and a transport-style or
canonical `delivery_failed` reason — unsuccessful outcomes always store a
non-null reason, and pre-existing null-error outcomes remain sweep-eligible
under the same predicate without any backfill),
and exhausted claims whose final attempt crashed before any outcome (the
redriven claim terminalizes them as `max_attempts_exhausted` without
sending). Terminal failures (`endpoint_missing`, `endpoint_disabled`,
`signing_secret_invalid`, `max_attempts_exhausted`) and exhausted outcomes
with a settled lease are never swept. Redriven rows are touched so a
still-queued delivery is redispatched at most once per stale window.
Deliveries under a live lease or recently queued are untouched, and on the
sync queue driver a lease-deferred job simply returns instead of
redispatching itself recursively, leaving recovery to this sweep or manual
retry.

## Merchant SDK (`aiarmada/affiliates`)

Merchant apps use `CaptureNetworkReferral` (middleware) plus
`NetworkPostbackGateway` instead of hand-rolled HTTP:

```php
use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;

$client = app(NetworkPostbackGateway::class);

$result = $client->report(
    linkCode: $linkCode,
    externalReference: $order->number,
    revenueMinor: $order->total_minor,
    networkClickedAt: $networkClickedAt,
    occurredAt: $occurredAt,
    engineTouchAt: $engineTouchAt,
    currency: $order->currency,
    couponCode: null,
    eventType: 'purchase',
    subIds: ['sub1' => 'blog', 'sub2' => 'sidebar'],
    commissionMinor: $approvedCommissionMinor,
    commissionCurrency: 'MYR',
    commissionEvidenceReference: $commissionEvidenceReference,
    networkClickId: $verifiedClickId, // managed link reports only
    redemptionReference: $verifiedRedemptionReference, // managed coupon reports only
);

$result->ok;        // bool
$result->decision;  // parsed decision array or null

$client->adjustConversion(
    linkCode: $linkCode,
    externalReference: $order->number,
    adjustmentReference: 'ADJ-1',
    deltaRevenueMinor: -1000,
    reason: 'partial refund',
    newCommissionMinor: $correctedCommissionMinor,
    commissionEvidenceReference: $adjustmentEvidenceReference,
);

$client->voidConversion(
    linkCode: $linkCode,
    externalReference: $order->number,
    reason: 'customer_refund',
);
```

All three methods return a `NetworkPostbackResult` DTO with `ok`, `status`,
`decision`, `legStatus`, `duplicate`, `body`, and `error` properties. The
SDK accepts canonical `sub1`, `sub2`, and `sub3` keys in `subIds`. The client short-circuits with
`error: 'no network attribution'` when neither a link code nor coupon is
present, and `error: 'network merchant not configured'` when the merchant config
is missing.

The SDK has no outbox: each merchant host must persist failed reports and retry
them with the same order reference.

## Independent managed correction evidence

For new adjustments or voids of managed remote conversions, the host must bind the canonical Affiliates `MerchantCorrectionEvidenceVerifier`. Its verification result must identify the original independently verified source event, the merchant site, conversion reference and event type, the correction identity, currency, prior net revenue and corrected target, and the correction occurrence. A site token or a request-supplied reason is not sufficient evidence. The network verifies the receipt against the locked original leg and stores the independent correction identity uniquely and immutably. Exact retries of an already recorded correction return the existing outcome. A consumed, expired or revoked promotion remains resolvable for historical correction; that lookup does not authorize new conversions. No independent verifier is supplied by default.

## Independently verified invoice allocations

For itemized paid invoices, deposits, installments and milestones, the merchant's independent event verifier must supply canonical merchant-scoped invoice, line and payment-allocation references, the actual paid minor-unit amount, the eligible minor-unit allocation and the immutable eligible total for that line. The verified event revenue is the eligible allocation, not an unfiltered invoice total. The `invoice_line_paid`, `deposit_paid`, `installment_paid` and `milestone_paid` event types fail closed without this evidence.

Affiliates owns the durable allocation registry. A retry of the same verified provider event does not consume the basis twice; another provider event claiming the same line/payment allocation is rejected. Different payment allocations are permitted only within the verified line's cumulative eligible amount and currency. A provider must correlate aliases across its source systems to the same canonical merchant scope and references; the registry cannot infer economic identity from similar invoice numbers. Native whole-order checkout cannot supply invoice allocations through the remote event path. Corrections do not reopen previously claimed gross basis: verified reversal/adjustment remains a separate workflow. This is an evidence identity and cap guard, not approval of a commission, cash payment, or a standalone customer dispute workflow.


## Managed service eligibility approval

Managed paid-service events and independently verified invoice allocations
also require the host's Affiliates VerifiedServiceAuthorization binding.
The canonical authority binds the selected financial route to an explicit
opaque eligibility approval. Payment evidence, site authentication and a
customer claim do not establish permission to compensate a referral. A
missing or denied approval prevents a new managed financial route; historical
accepted replays and corrections retain their original authority. External
program operators retain responsibility for their own legal authorization.
