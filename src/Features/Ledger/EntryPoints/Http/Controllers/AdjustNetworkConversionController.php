<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers;

use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferCouponRecord;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferLinkRecord;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordIntegrationSignal;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

final class AdjustNetworkConversionController extends Controller
{
    public function __invoke(
        Request $request,
        SitesApi $sites,
        AttributionApi $attribution,
        LedgerApi $ledger,
        ProgramAttributionAuthority $authority,
        AdjustConversionLeg $adjustConversionLeg,
        RecordIntegrationSignal $signals,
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
            'event_type' => ['nullable', 'string', 'max:64'],
            'adjustment_reference' => ['required', 'string', 'max:120'],
            'delta_revenue_minor' => ['required_without:new_revenue_minor', 'prohibits:new_revenue_minor', 'nullable', 'integer'],
            'new_revenue_minor' => ['required_without:delta_revenue_minor', 'nullable', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:120'],
            'new_commission_minor' => ['nullable', 'integer', 'min:0'],
            'commission_evidence_reference' => ['nullable', 'string', 'max:120'],
        ]);

        $validated['external_reference'] = mb_trim((string) $validated['external_reference']);
        $validated['adjustment_reference'] = mb_trim((string) $validated['adjustment_reference']);

        if ($validated['external_reference'] === '' || $validated['adjustment_reference'] === '') {
            return response()->json(['message' => 'The external and adjustment references are required.'], 422);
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

        if ($link instanceof OfferLinkRecord && $link->siteId !== null && $link->siteId !== $site->id) {
            return response()->json(['message' => 'Link not found.'], 404);
        }

        if ($linkCode !== null && ! $link instanceof OfferLinkRecord) {
            return response()->json(['message' => 'Link not found.'], 404);
        }

        if ($couponCode !== null && ! $coupon instanceof OfferCouponRecord) {
            return response()->json(['message' => 'Coupon not found.'], 404);
        }

        $linkId = $link instanceof OfferLinkRecord ? $link->id : null;
        $resolvedCouponCode = $coupon instanceof OfferCouponRecord ? $coupon->code : null;

        $leg = $ledger->findLegByLinkOrCouponUnscoped($linkId, $resolvedCouponCode, $validated['external_reference'], $eventType, $site->id);

        if ($leg === null) {
            return response()->json(['message' => 'Conversion not found.'], 404);
        }

        $delta = isset($validated['delta_revenue_minor']) ? (int) $validated['delta_revenue_minor'] : null;
        $newRevenue = isset($validated['new_revenue_minor']) ? (int) $validated['new_revenue_minor'] : null;

        $reason = is_string($validated['reason'] ?? null) && $validated['reason'] !== ''
            ? $validated['reason']
            : 'adjustment';

        try {
            $sourceCorrection = null;

            if ($leg->managedProgramId !== null) {
                $existing = $ledger->findLegByIdempotencyKeyUnscoped('adj:' . $leg->id . ':' . $validated['adjustment_reference']);

                if ($existing === null) {
                    $sourceCorrection = $authority->verifyManagedCorrection($site->id, $leg->externalReference, $leg->eventType, $validated['adjustment_reference'], 'adjust');
                }
            }

            $adjustment = $adjustConversionLeg->execute(
                $leg->id,
                $validated['adjustment_reference'],
                $delta,
                $reason,
                $newRevenue,
                isset($validated['new_commission_minor']) ? (int) $validated['new_commission_minor'] : null,
                $validated['commission_evidence_reference'] ?? null,
                $sourceCorrection,
                remote: true,
                authorizedSiteId: $site->id,
            );
        } catch (CapExceededException | InvalidArgumentException $exception) {
            $signals->execute($site->id, 'request', 'failed', 'adjust:invalid');

            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $signals->execute($site->id, 'request', 'success', 'adjust:success');

        return response()->json([
            'ok' => true,
            'conversion' => $adjustment->toSnapshot(),
        ]);
    }
}
