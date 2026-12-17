<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers;

use AIArmada\AffiliateNetwork\Features\Ledger\Actions\HandleMerchantTestEvent;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

final class TestIntegrationEventController extends Controller
{
    public function __invoke(Request $request, SitesApi $sites, HandleMerchantTestEvent $handler): JsonResponse
    {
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
            'kind' => ['nullable', 'string', 'in:conversion,refund,reversal,dedup'],
            'external_reference' => ['required', 'string', 'max:120'],
            'reverses_reference' => ['nullable', 'string', 'max:120'],
            'revenue_minor' => ['required', 'integer', 'min:0'],
            'commission_minor' => ['nullable', 'integer', 'min:0'],
            'currency' => ['required', 'string', 'size:3'],
        ]);

        try {
            $result = $handler->execute($site->id, $validated);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'test' => true,
            'no_financial_effect' => true,
            'genuine_evidence' => false,
            'duplicate' => $result['duplicate'] ?? false,
            'result' => $result,
        ]);
    }
}
