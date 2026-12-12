<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

final class IssueCatalogToken
{
    public function execute(AffiliateSite $site): string
    {
        $connection = (new AffiliateSite)->getConnection();

        if (! $site->exists || $site->getConnection() !== $connection) {
            throw new RuntimeException('Catalog token issuance requires a persisted site on the configured connection.');
        }

        return $connection->transaction(function () use ($site): string {
            $locked = AffiliateSite::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(AffiliateSite::class, (string) $site->getKey(), lockForUpdate: true)
                : AffiliateSite::query()->whereKey($site->getKey())->lockForUpdate()->firstOrFail();

            $token = Str::random(48);

            if (! $locked->forceFill([
                'catalog_token_encrypted' => encrypt($token),
                'catalog_token_issued_at' => CarbonImmutable::now(),
            ])->save()) {
                throw new RuntimeException('Catalog token issuance was cancelled.');
            }

            $site->refresh();

            return $token;
        });
    }
}
