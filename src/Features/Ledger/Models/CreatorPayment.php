<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Models;

use AIArmada\AffiliateNetwork\Data\VerifiedCreatorPayment;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property string $id
 * @property string $leg_id
 * @property string $site_id
 * @property string $affiliate_id
 * @property string $payer_reference
 * @property string $provider
 * @property string $transaction_id
 * @property string $reference
 * @property int $amount_minor
 * @property string $currency
 * @property string $confirmation_key
 * @property CarbonImmutable $confirmed_at
 */
final class CreatorPayment extends Model
{
    use HasUuids;
    use ScopesByBelongsToOwner;

    protected $fillable = [
        'leg_id',
        'site_id',
        'affiliate_id',
        'payer_reference',
        'provider',
        'transaction_id',
        'reference',
        'amount_minor',
        'currency',
        'confirmation_key',
        'confirmed_at',
    ];

    protected static function ownerViaRelation(): string
    {
        return 'site';
    }

    protected static function ownerTableConfigKey(): string
    {
        return 'affiliate-network.owner';
    }

    public function getTable(): string
    {
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return config('affiliate-network.database.tables.creator_payments', $prefix . 'creator_payments');
    }

    /** @return BelongsTo<Model, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(RelatedModelResolver::resolve('site'), 'site_id');
    }

    public function toEvidence(): VerifiedCreatorPayment
    {
        return new VerifiedCreatorPayment(
            $this->leg_id,
            $this->site_id,
            $this->affiliate_id,
            $this->payer_reference,
            $this->provider,
            $this->transaction_id,
            $this->reference,
            $this->amount_minor,
            $this->currency,
            $this->confirmed_at,
        );
    }

    public function matchesLeg(NetworkConversionLeg $leg): bool
    {
        $evidence = $this->toEvidence();

        return $evidence->matchesLeg($leg->toSnapshot()) && hash_equals($evidence->key(), $this->confirmation_key);
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Verified creator payment evidence is immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Verified creator payment evidence cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'confirmed_at' => 'immutable_datetime'];
    }
}
