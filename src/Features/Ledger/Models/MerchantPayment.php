<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Models;

use AIArmada\AffiliateNetwork\Data\VerifiedMerchantPayment;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property string $id
 * @property string $statement_id
 * @property string $site_id
 * @property string $currency
 * @property int $amount_minor
 * @property string $reference
 * @property string $provider
 * @property string $transaction_id
 * @property string $confirmation_key
 * @property CarbonImmutable $confirmed_at
 */
final class MerchantPayment extends Model
{
    use HasUuids;
    use ScopesByBelongsToOwner;

    protected $fillable = [
        'statement_id',
        'site_id',
        'currency',
        'amount_minor',
        'reference',
        'provider',
        'transaction_id',
        'confirmation_key',
        'confirmed_at',
    ];

    protected static function ownerViaRelation(): string
    {
        return 'statement';
    }

    protected static function ownerTableConfigKey(): string
    {
        return 'affiliate-network.owner';
    }

    public function getTable(): string
    {
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return config('affiliate-network.database.tables.merchant_payments', $prefix . 'merchant_payments');
    }

    /** @return BelongsTo<MerchantStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(MerchantStatement::class, 'statement_id');
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Verified merchant payment evidence is immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Verified merchant payment evidence cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'confirmed_at' => 'immutable_datetime'];
    }

    public function matchesStatement(MerchantStatement $statement): bool
    {
        if ($this->statement_id !== $statement->id || $this->site_id !== $statement->site_id
            || $this->currency !== $statement->currency || $this->amount_minor <= 0
            || mb_trim($this->reference) === '' || mb_trim($this->provider) === ''
            || mb_trim($this->transaction_id) === '' || $this->confirmed_at->isAfter(CarbonImmutable::now())) {
            return false;
        }

        $payment = new VerifiedMerchantPayment(
            $this->statement_id,
            $this->site_id,
            $this->provider,
            $this->transaction_id,
            $this->reference,
            $this->amount_minor,
            $this->currency,
            $this->confirmed_at,
        );

        return hash_equals($payment->key(), $this->confirmation_key);
    }
}
