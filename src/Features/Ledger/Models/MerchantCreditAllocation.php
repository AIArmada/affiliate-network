<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Models;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property string $id
 * @property string $credit_statement_id
 * @property string $statement_id
 * @property string $site_id
 * @property string $currency
 * @property int $amount_minor
 * @property string $reference
 * @property CarbonImmutable $authorized_at
 */
final class MerchantCreditAllocation extends Model
{
    use HasUuids;
    use ScopesByBelongsToOwner;

    protected $fillable = ['credit_statement_id', 'statement_id', 'site_id', 'currency', 'amount_minor', 'reference', 'authorized_at'];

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

        return config('affiliate-network.database.tables.merchant_credit_allocations', $prefix . 'merchant_credit_allocations');
    }

    /** @return BelongsTo<MerchantStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(MerchantStatement::class, 'statement_id');
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Merchant credit allocations are immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Merchant credit allocations cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'authorized_at' => 'immutable_datetime'];
    }

    public function matchesStatement(MerchantStatement $statement, bool $asSource): bool
    {
        if ($this->credit_statement_id === $this->statement_id || $this->site_id !== $statement->site_id
            || $this->currency !== $statement->currency || $this->amount_minor <= 0
            || mb_trim($this->reference) === '' || $this->authorized_at->isFuture()
            || ($asSource ? $this->credit_statement_id !== $statement->id : $this->statement_id !== $statement->id)) {
            return false;
        }

        $other = MerchantStatement::query()->withoutOwnerScope()->find($asSource ? $this->statement_id : $this->credit_statement_id);

        if ($other === null || $other->site_id !== $statement->site_id || $other->currency !== $statement->currency
            || $other->owner_type !== $statement->owner_type || $other->owner_id !== $statement->owner_id) {
            return false;
        }

        $credit = $asSource ? $statement : $other;
        $receivable = $asSource ? $other : $statement;

        return $credit->status === SettlementStatus::Issued
            && $credit->commission_minor < 0
            && $this->amount_minor <= -$credit->commission_minor
            && in_array($receivable->status, [SettlementStatus::Issued, SettlementStatus::CreditSettled], true)
            && $receivable->commission_minor > 0
            && $this->amount_minor <= $receivable->commission_minor;
    }
}
