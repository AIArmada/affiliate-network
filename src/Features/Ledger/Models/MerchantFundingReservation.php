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
 * @property string|null $leg_id
 * @property string $currency
 * @property int $amount_minor
 * @property int $funded_minor
 * @property string $status
 * @property string|null $reference
 * @property CarbonImmutable $reserved_at
 * @property CarbonImmutable|null $consumed_at
 * @property CarbonImmutable|null $released_at
 */
final class MerchantFundingReservation extends Model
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

    protected $fillable = ['site_id', 'leg_id', 'currency', 'amount_minor', 'funded_minor', 'status', 'reference', 'reserved_at', 'consumed_at', 'released_at'];

    public function getTable(): string
    {
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return config('affiliate-network.database.tables.merchant_funding_reservations', $prefix . 'merchant_funding_reservations');
    }

    /** @return BelongsTo<AffiliateSite, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(AffiliateSite::class, 'site_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $reservation): void {
            if ($reservation->isDirty(['site_id', 'leg_id', 'currency', 'amount_minor', 'funded_minor', 'reserved_at'])) {
                throw new LogicException('Merchant funding reservation identity and amount are immutable.');
            }
            if ($reservation->getOriginal('status') === 'released' && $reservation->isDirty(['status', 'consumed_at', 'released_at'])) {
                throw new LogicException('Released merchant funding reservations are immutable.');
            }

            if ($reservation->isDirty('consumed_at') && $reservation->getOriginal('consumed_at') !== null) {
                throw new LogicException('Consumed merchant funding reservation evidence is immutable.');
            }
        });
        static::deleting(static function (): never {
            throw new LogicException('Merchant funding reservations cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'funded_minor' => 'integer', 'reserved_at' => 'immutable_datetime', 'consumed_at' => 'immutable_datetime', 'released_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
