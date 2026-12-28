<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Data\SiteStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\Concerns\ValidatesSiteInput;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class UpdateSite
{
    use ValidatesSiteInput;

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(AffiliateSite $site, array $data): AffiliateSite
    {
        if (is_string($data['domain'] ?? null)) {
            $data['domain'] = mb_strtolower(mb_trim($data['domain']));
        }

        return DB::transaction(function () use ($site, $data): AffiliateSite {
            $site = AffiliateSite::query()->whereKey($site->getKey())->lockForUpdate()->firstOrFail();

            $rules = self::siteRules($site);
            unset($rules['status'], $rules['verification_method'], $rules['verified_at']);
            $validated = self::normalizeSiteData(Validator::make($data, $rules)->validate());

            if ($validated['domain'] !== mb_strtolower($site->domain)) {
                if ($site->status === SiteStatus::Verified) {
                    $validated['status'] = SiteStatus::Pending;
                }

                $validated['verified_at'] = null;
                $validated['verification_method'] = null;
                $validated['verification_token'] = 'affiliatenetwork-verify-' . Str::random(32);
            }

            $site->update($validated);

            return $site->refresh();
        });
    }
}
