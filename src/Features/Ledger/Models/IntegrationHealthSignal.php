<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Models;

use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property string $id
 * @property string $site_id
 * @property string $kind
 * @property string $status
 * @property string|null $reference
 * @property string|null $summary
 * @property array<string, mixed>|null $details
 * @property string|null $idempotency_key
 * @property CarbonImmutable $occurred_at
 */
final class IntegrationHealthSignal extends Model
{
    use HasUuids;
    use ScopesByBelongsToOwner;

    protected static function ownerViaRelation(): string
    {
        return 'site';
    }

    protected static function ownerTableConfigKey(): string
    {
        return 'affiliate-network.owner';
    }

    protected $fillable = ['site_id', 'kind', 'status', 'reference', 'summary', 'details', 'idempotency_key', 'occurred_at'];

    public function getTable(): string
    {
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return config('affiliate-network.database.tables.integration_health_signals', $prefix . 'integration_health_signals');
    }

    /** @return BelongsTo<AffiliateSite, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(AffiliateSite::class, 'site_id');
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Integration health signals are immutable.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Integration health signals cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['details' => 'array', 'occurred_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
