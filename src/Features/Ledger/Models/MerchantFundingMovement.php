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
 * @property string $currency
 * @property string $type
 * @property int $amount_minor
 * @property int|null $balance_after_minor
 * @property string|null $leg_id
 * @property string|null $reference
 * @property string|null $evidence_key
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $occurred_at
 */
final class MerchantFundingMovement extends Model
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

    protected $fillable = ['site_id', 'currency', 'type', 'amount_minor', 'balance_after_minor', 'leg_id', 'reference', 'evidence_key', 'metadata', 'occurred_at'];

    public function getTable(): string
    {
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return config('affiliate-network.database.tables.merchant_funding_movements', $prefix . 'merchant_funding_movements');
    }

    /** @return BelongsTo<AffiliateSite, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(AffiliateSite::class, 'site_id');
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Merchant funding movements are immutable.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Merchant funding movements cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'balance_after_minor' => 'integer', 'metadata' => 'array', 'occurred_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
