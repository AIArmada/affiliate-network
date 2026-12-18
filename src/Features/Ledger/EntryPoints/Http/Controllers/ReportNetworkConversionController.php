<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers;

use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\CommercialEventIdentity;
use AIArmada\AffiliateNetwork\Data\ExternalCommissionOutcome;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Exceptions\AffiliateProfileRequired;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Exceptions\RestrictionViolatedException;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferCouponRecord;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferLinkRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordIntegrationSignal;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

final class ReportNetworkConversionController extends Controller
{
    public function __invoke(
        Request $request,
        SitesApi $sites,
        AttributionApi $attribution,
        CatalogApi $catalog,
        LedgerApi $ledger,
        RecordNetworkConversion $recordConversion,
        ProgramAttributionAuthority $authority,
        RecordIntegrationSignal $signals,
        PostbacksApi $postbacks,
    ): JsonResponse {
        $siteIdentifier = $request->input('site');
        $site = is_string($siteIdentifier) && mb_trim($siteIdentifier) !== ''
            ? $sites->findByIdOrDomainUnscoped($siteIdentifier)
            : null;

        if (! $site instanceof SiteRecord || ! $sites->matchesCatalogToken($site->id, $request->bearerToken())) {
            return response()->json(['message' => 'Invalid site credentials.'], 401);
        }

        if (! $site->isVerified()) {
            return response()->json(['message' => 'Site is not verified.'], 403);
        }

        $validated = $request->validate([
            'site' => ['required', 'string', 'max:255'],
            'link_code' => ['required_without:coupon_code', 'nullable', 'string', 'max:64'],
            'coupon_code' => ['required_without:link_code', 'nullable', 'string', 'max:64'],
            'external_reference' => ['required', 'string', 'max:120'],
            'revenue_minor' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'commission_minor' => ['nullable', 'integer', 'min:0'],
            'commission_currency' => ['nullable', 'string', 'size:3'],
            'commission_evidence_reference' => ['nullable', 'string', 'max:120'],
            'event_type' => ['nullable', 'string', 'max:64'],
            'sub_id' => ['nullable', 'string', 'max:255'],
            'sub_id_2' => ['nullable', 'string', 'max:255'],
            'sub_id_3' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:2'],
            'channel' => ['nullable', 'string', 'max:64'],
            'device' => ['nullable', 'string', 'max:32'],
            'engine_touch_at' => ['present', 'nullable', 'date'],
            'occurred_at' => ['required', 'date'],
            'network_clicked_at' => ['required', 'date'],
            'network_click_id' => ['nullable', 'uuid'],
            'redemption_reference' => ['nullable', 'string', 'max:120'],
            'attribution_winner' => ['nullable', 'string', 'in:engine,network'],
            'attribution_decision_reason' => ['nullable', 'string', 'max:64'],
        ]);

        $occurredAt = CarbonImmutable::parse($validated['occurred_at'])->startOfSecond();
        $networkClickedAt = CarbonImmutable::parse($validated['network_clicked_at']);
        $engineTouchAt = isset($validated['engine_touch_at'])
            ? CarbonImmutable::parse($validated['engine_touch_at'])
            : null;

        if ($networkClickedAt->greaterThan(CarbonImmutable::now()->addMinutes(5))
            || ($engineTouchAt !== null && $engineTouchAt->greaterThan(CarbonImmutable::now()->addMinutes(5)))) {
            return response()->json(['message' => 'Attribution touches cannot be more than five minutes in the future.'], 422);
        }

        if ($occurredAt->greaterThan(CarbonImmutable::now()->addMinutes(5))
            || $networkClickedAt->greaterThan($occurredAt)
            || ($engineTouchAt !== null && $engineTouchAt->greaterThan($occurredAt))) {
            return response()->json(['message' => 'Transaction occurrence must not precede its attribution touches or be more than five minutes in the future.'], 422);
        }

        $validated['external_reference'] = mb_trim((string) $validated['external_reference']);

        if ($validated['external_reference'] === '') {
            return response()->json(['message' => 'The external reference field is required.'], 422);
        }

        $eventType = is_string($validated['event_type'] ?? null) && mb_trim($validated['event_type']) !== ''
            ? mb_trim($validated['event_type'])
            : 'purchase';

        $linkCode = is_string($validated['link_code'] ?? null) && $validated['link_code'] !== ''
            ? $validated['link_code']
            : null;
        $couponCode = is_string($validated['coupon_code'] ?? null) && $validated['coupon_code'] !== ''
            ? $validated['coupon_code']
            : null;

        $link = $linkCode === null ? null : $attribution->findLinkBySlugUnscoped($linkCode);
        $coupon = $couponCode === null ? null : $attribution->findCouponForSite($site->id, $couponCode);

        if ($linkCode !== null && ! $link instanceof OfferLinkRecord) {
            return response()->json(['message' => 'Link not found.'], 404);
        }

        if ($link instanceof OfferLinkRecord && $link->siteId !== null && $link->siteId !== $site->id) {
            return response()->json(['message' => 'Link not found.'], 404);
        }

        if ($couponCode !== null && ! $coupon instanceof OfferCouponRecord) {
            return response()->json(['message' => 'Coupon not found.'], 404);
        }

        if ($link instanceof OfferLinkRecord && $coupon instanceof OfferCouponRecord
            && ($link->offerId !== $coupon->offerId || $link->affiliateId !== $coupon->affiliateId)) {
            return response()->json(['message' => 'Link and coupon refer to different attribution targets.'], 422);
        }

        $offerId = $link instanceof OfferLinkRecord
            ? $link->offerId
            : ($coupon instanceof OfferCouponRecord ? $coupon->offerId : null);
        $affiliateId = $link instanceof OfferLinkRecord
            ? $link->affiliateId
            : ($coupon instanceof OfferCouponRecord ? $coupon->affiliateId : null);

        if ($offerId === null || $affiliateId === null) {
            return response()->json(['message' => 'Conversion target not resolvable.'], 404);
        }

        $offer = $catalog->findOfferUnscoped($offerId);

        if ($offer === null || $offer->siteId !== $site->id) {
            return response()->json(['message' => 'Offer not found.'], 404);
        }

        $idempotencyKey = CommercialEventIdentity::key($site->id, $validated['external_reference'], $eventType);
        $currency = isset($validated['currency']) ? mb_strtoupper($validated['currency']) : null;
        $externalCommission = null;
        $hasExternalCommission = isset($validated['commission_minor']) || isset($validated['commission_currency']) || isset($validated['commission_evidence_reference']);

        if ($hasExternalCommission) {
            if ($offer->managedProgramId !== null || ! isset($validated['commission_minor'], $validated['commission_currency'], $validated['commission_evidence_reference'])) {
                return response()->json(['message' => 'External commission evidence is incomplete or conflicts with managed program authority.'], 422);
            }

            try {
                $externalCommission = new ExternalCommissionOutcome($site->id, $validated['external_reference'], $eventType, (int) $validated['commission_minor'], $validated['commission_currency'], $validated['commission_evidence_reference']);
            } catch (InvalidArgumentException $exception) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }
        }

        $existing = $ledger->findLegByIdempotencyKeyUnscoped($idempotencyKey);

        if ($existing !== null) {
            if ($existing->offerId !== $offerId
                || $existing->affiliateId !== $affiliateId
                || $existing->siteId !== $site->id
                || $existing->linkId !== ($link instanceof OfferLinkRecord ? $link->id : null)
                || $existing->couponCode !== ($coupon instanceof OfferCouponRecord ? $coupon->code : null)
                || $existing->revenueMinor !== (int) $validated['revenue_minor']
                || ! $existing->occurredAt?->equalTo($occurredAt)
                || $existing->revenueCurrency !== $currency
                || $existing->redemptionReference !== ($validated['redemption_reference'] ?? null)
                || $existing->verifiedClickId !== ($validated['network_click_id'] ?? null)
                || $existing->subId !== ($validated['sub_id'] ?? null)
                || $existing->subId2 !== ($validated['sub_id_2'] ?? null)
                || $existing->subId3 !== ($validated['sub_id_3'] ?? null)
                || ($existing->status !== LegStatus::Superseded && ! ExternalCommissionOutcome::matchesRecorded($existing->metadata['external_commission_outcome'] ?? null, $externalCommission))) {
                $signals->execute($site->id, 'request', 'failed', 'report:conflict');

                return response()->json(['message' => 'Commercial event already has different recorded terms.'], 409);
            }

            if ($existing->localOrderId !== null || $existing->managedProgramId !== null) {
                try {
                    $source = $authority->verifyManagedEvent(
                        $site->id,
                        $validated['external_reference'],
                        $eventType,
                        (int) $validated['revenue_minor'],
                        $currency,
                        $occurredAt,
                        $validated['network_click_id'] ?? null,
                        $validated['redemption_reference'] ?? null,
                    );
                } catch (CommercialEventConflict $exception) {
                    $signals->execute($site->id, 'request', 'failed', 'report:conflict');

                    return response()->json(['message' => $exception->getMessage()], 409);
                } catch (InvalidArgumentException $exception) {
                    $signals->execute($site->id, 'request', 'failed', 'report:invalid');

                    return response()->json(['message' => $exception->getMessage()], 422);
                }

                if ($source->localOrderId !== $existing->localOrderId || $existing->status === LegStatus::Provisional) {
                    $signals->execute($site->id, 'request', 'failed', 'report:conflict');

                    return response()->json(['message' => 'Native order correlation is unverified or its attribution is not finalized.'], 409);
                }

                if ($existing->localOrderId !== null && ! $source->matchesNativeAttribution($existing)) {
                    $signals->execute($site->id, 'request', 'failed', 'report:conflict');

                    return response()->json(['message' => 'Verified event conflicts with finalized native attribution evidence.'], 409);
                }

                if ($existing->localOrderId === null && ! $source->matchesRecorded($existing->metadata['source_event_evidence'] ?? null)) {
                    $signals->execute($site->id, 'request', 'failed', 'report:conflict');

                    return response()->json(['message' => 'Managed source event evidence conflicts with the recorded conversion.'], 409);
                }
            }

            if ($existing->status !== LegStatus::Provisional) {
                $postbacks->enqueueForLeg($existing, PostbackEventType::ConversionRecorded);
            }

            return $this->duplicateResponse($existing, $link, $attribution);
        }

        $verifiedClickId = null;
        $redemption = null;

        if ($offer->managedProgramId !== null) {
            $clickId = $validated['network_click_id'] ?? null;
            if ($clickId !== null && ! $link instanceof OfferLinkRecord) {
                return response()->json(['message' => 'Click evidence requires a managed promotion link.'], 422);
            }

            $verifiedTouch = $link instanceof OfferLinkRecord && is_string($clickId)
                ? $attribution->verifiedManagedLinkTouch($link, $clickId)
                : null;

            if ($link instanceof OfferLinkRecord && ($verifiedTouch === null || $verifiedTouch->startOfSecond()->greaterThan($occurredAt))) {
                return response()->json(['message' => 'Managed conversion requires a verified human click on its canonical promotion.'], 422);
            }

            $ttlMinutes = $offer->cookieDays !== null
                ? $offer->cookieDays * 1440
                : (int) config('affiliate-network.cookies.ttl_minutes', 43200);
            if ($verifiedTouch !== null && $ttlMinutes > 0 && $verifiedTouch->addMinutes($ttlMinutes)->lessThan($occurredAt)) {
                return response()->json(['message' => 'Managed promotion click is outside the attribution window.'], 422);
            }

            if ($verifiedTouch !== null) {
                $networkClickedAt = $verifiedTouch;
                $verifiedClickId = $clickId;
            }

            if ($coupon instanceof OfferCouponRecord) {
                $reference = $validated['redemption_reference'] ?? null;

                try {
                    $redemption = is_string($reference) && app()->bound(ManagedPromotionCodes::class)
                        ? app(ManagedPromotionCodes::class)->verifyRedemption($site->id, $reference)
                        : null;
                } catch (InvalidArgumentException $exception) {
                    return response()->json(['message' => $exception->getMessage()], 422);
                }

                if ($redemption === null || $coupon->canonicalPromotionCodeId === null
                    || ! $redemption->matches($coupon->canonicalPromotionCodeId, $site->id, $offer->managedProgramId, $affiliateId, $validated['external_reference'], $eventType, (int) $validated['revenue_minor'], $currency, $occurredAt)
                    || $attribution->resolveCouponForSite($site->id, $coupon->code, $redemption->redeemedAt) === null) {
                    return response()->json(['message' => 'Managed coupon requires independently verified canonical redemption evidence.'], 422);
                }

                if ($verifiedTouch === null || $redemption->redeemedAt->gt($verifiedTouch)) {
                    $networkClickedAt = $redemption->redeemedAt;
                }
            } elseif (isset($validated['redemption_reference'])) {
                return response()->json(['message' => 'Redemption evidence requires a managed coupon.'], 422);
            }
        } elseif (isset($validated['redemption_reference']) || isset($validated['network_click_id'])) {
            return response()->json(['message' => 'Canonical promotion evidence requires a managed offer.'], 422);
        } elseif ($coupon instanceof OfferCouponRecord && $attribution->resolveCouponForSite($site->id, $coupon->code, $networkClickedAt) === null) {
            return response()->json(['message' => 'Coupon not found.'], 404);
        }

        if (! $catalog->wasOfferActiveAt($offerId, $networkClickedAt)) {
            return response()->json(['message' => 'Offer was not active at the click time.'], 410);
        }

        if ($link instanceof OfferLinkRecord && (! $link->isActive || $link->isExpired)) {
            return response()->json(['message' => 'Link is no longer active.'], 410);
        }

        $sourceEvidence = null;

        try {
            if ($offer->managedProgramId !== null) {
                $sourceEvidence = $authority->verifyManagedEvent(
                    $site->id,
                    $validated['external_reference'],
                    $eventType,
                    (int) $validated['revenue_minor'],
                    $currency,
                    $occurredAt,
                    $verifiedClickId,
                    $redemption?->evidenceReference,
                );

                if ($sourceEvidence->localOrderId !== null) {
                    $local = $ledger->findLocalOrderLegUnscoped($sourceEvidence->localOrderId);

                    if ($local === null || $local->status === LegStatus::Provisional
                        || $local->siteId !== $site->id || $local->offerId !== $offerId
                        || $local->affiliateId !== $affiliateId || $local->eventType !== $eventType
                        || $local->linkId !== ($link instanceof OfferLinkRecord ? $link->id : null)
                        || $local->couponCode !== ($coupon instanceof OfferCouponRecord ? $coupon->code : null)
                        || $local->verifiedClickId !== $verifiedClickId
                        || $local->subId !== ($validated['sub_id'] ?? null)
                        || $local->subId2 !== ($validated['sub_id_2'] ?? null)
                        || $local->subId3 !== ($validated['sub_id_3'] ?? null)
                        || $local->redemptionReference !== $redemption?->evidenceReference
                        || $local->revenueMinor !== (int) $validated['revenue_minor']
                        || $local->revenueCurrency !== $currency || ! $local->occurredAt?->equalTo($occurredAt)
                        || ! $sourceEvidence->matchesNativeAttribution($local)) {
                        $signals->execute($site->id, 'request', 'failed', 'report:conflict');

                        return response()->json(['message' => 'Native order attribution is pending or conflicts with the verified commercial event.'], 409);
                    }

                    $postbacks->enqueueForLeg($local, PostbackEventType::ConversionRecorded);

                    return $this->duplicateResponse($local, $link, $attribution);
                }

                $engineTouchAt = $sourceEvidence->engineTouchAt;
            }

            $decision = $authority->decide(
                $engineTouchAt,
                $networkClickedAt,
                $validated['attribution_winner'] ?? null,
                $validated['attribution_decision_reason'] ?? null,
                $offer->managedProgramId !== null,
            );
        } catch (CommercialEventConflict $exception) {
            $signals->execute($site->id, 'request', 'failed', 'report:conflict');

            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (InvalidArgumentException $exception) {
            $signals->execute($site->id, 'request', 'failed', 'report:invalid');

            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $status = $decision['attribution_winner'] === 'engine' ? LegStatus::Superseded : LegStatus::Posted;

        if ($status !== LegStatus::Superseded && $offer->managedProgramId === null && $externalCommission === null) {
            $signals->execute($site->id, 'request', 'failed', 'report:missing_external_commission');

            return response()->json(['message' => 'External programs require a commission amount, currency and merchant evidence reference.'], 422);
        }

        try {
            $leg = $recordConversion->execute(
                offerId: $offerId,
                affiliateId: $affiliateId,
                revenueMinor: (int) $validated['revenue_minor'],
                currency: $currency,
                externalReference: $validated['external_reference'],
                eventType: $eventType,
                status: $status,
                linkId: $link instanceof OfferLinkRecord ? $link->id : null,
                couponCode: $coupon instanceof OfferCouponRecord ? $coupon->code : null,
                linkCode: $link instanceof OfferLinkRecord ? $link->slug : null,
                subId: $validated['sub_id'] ?? null,
                subId2: $validated['sub_id_2'] ?? null,
                subId3: $validated['sub_id_3'] ?? null,
                metadata: $decision,
                country: $validated['country'] ?? null,
                channel: $validated['channel'] ?? null,
                device: $validated['device'] ?? null,
                occurredAt: $occurredAt,
                externalCommission: $externalCommission,
                redemption: $redemption,
                verifiedClickId: $verifiedClickId,
                sourceEvidence: $sourceEvidence,
                authenticatedSiteId: $site->id,
            );
        } catch (CommercialEventConflict $exception) {
            $signals->execute($site->id, 'request', 'failed', 'report:conflict');

            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (AffiliateProfileRequired $exception) {
            $signals->execute($site->id, 'request', 'failed', 'report:affiliate_profile_required');

            return response()->json([
                'error' => 'affiliate_profile_required',
                'message' => $exception->getMessage(),
            ], 422);
        } catch (InvalidArgumentException $exception) {
            $signals->execute($site->id, 'request', 'failed', 'report:invalid');

            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (CapExceededException | RestrictionViolatedException $exception) {
            $signals->execute($site->id, 'request', 'failed', 'report:cap_or_restriction');

            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $signals->execute($site->id, 'request', 'success', 'report:success');

        return response()->json([
            'ok' => true,
            'duplicate' => ! $leg->wasRecentlyCreated,
            'network' => $link instanceof OfferLinkRecord
                ? $attribution->linkStats($link->id)
                : null,
            'conversion' => $leg->toSnapshot(),
            'decision' => [
                'attribution_winner' => $leg->metadata['attribution_winner'] ?? null,
                'attribution_decision_reason' => $leg->metadata['attribution_decision_reason'] ?? null,
            ],
        ]);
    }

    private function duplicateResponse(NetworkLegSnapshot $leg, ?OfferLinkRecord $link, AttributionApi $attribution): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'duplicate' => true,
            'network' => $link instanceof OfferLinkRecord ? $attribution->linkStats($link->id) : null,
            'conversion' => $leg,
            'decision' => [
                'attribution_winner' => $leg->metadata['attribution_winner'] ?? null,
                'attribution_decision_reason' => $leg->metadata['attribution_decision_reason'] ?? null,
            ],
        ]);
    }
}
