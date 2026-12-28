<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Models;

use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Database\Factories\MerchantStatementFactory;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $site_id
 * @property string $statement_number
 * @property SettlementStatus $status
 * @property string $currency
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property int $leg_count
 * @property int $gross_revenue_minor
 * @property int $commission_minor
 * @property int $fee_minor
 * @property int $payout_minor
 * @property CarbonImmutable|null $issued_at
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $paid_at
 * @property int $received_minor
 * @property int $credit_applied_minor
 * @property int $credit_allocated_minor
 * @property CarbonImmutable|null $credit_settled_at
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class MerchantStatement extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'affiliate-network.owner';

    protected static function newFactory(): MerchantStatementFactory
    {
        return MerchantStatementFactory::new();
    }

    protected $attributes = ['received_minor' => 0, 'credit_applied_minor' => 0, 'credit_allocated_minor' => 0];

    protected $fillable = [
        'owner_type',
        'owner_id',
        'site_id',
        'statement_number',
        'status',
        'currency',
        'period_start',
        'period_end',
        'leg_count',
        'gross_revenue_minor',
        'commission_minor',
        'fee_minor',
        'payout_minor',
        'issued_at',
        'due_at',
        'paid_at',
        'received_minor',
        'credit_applied_minor',
        'credit_allocated_minor',
        'credit_settled_at',
        'metadata',
    ];

    public function getTable(): string
    {
        $tables = config('affiliate-network.database.tables', []);
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return $tables['merchant_statements'] ?? $prefix . 'merchant_statements';
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(RelatedModelResolver::resolve('site'), 'site_id');
    }

    /**
     * @return HasMany<NetworkConversionLeg, $this>
     */
    public function legs(): HasMany
    {
        return $this->hasMany(NetworkConversionLeg::class, 'statement_id');
    }

    /** @return HasMany<MerchantPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(MerchantPayment::class, 'statement_id');
    }

    /** @return HasMany<MerchantCreditAllocation, $this> */
    public function appliedCredits(): HasMany
    {
        return $this->hasMany(MerchantCreditAllocation::class, 'statement_id');
    }

    /** @return HasMany<MerchantCreditAllocation, $this> */
    public function allocatedCredits(): HasMany
    {
        return $this->hasMany(MerchantCreditAllocation::class, 'credit_statement_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $statement): void {
            $previous = $statement->getOriginal('status');

            if ($previous !== SettlementStatus::Draft && $statement->status === SettlementStatus::Draft) {
                throw new LogicException('Issued merchant statements cannot be reverted to draft.');
            }

            if ($previous !== SettlementStatus::Draft && $statement->isDirty(['owner_type', 'owner_id', 'site_id', 'statement_number', 'currency', 'period_start', 'period_end', 'leg_count', 'gross_revenue_minor', 'commission_minor', 'fee_minor', 'payout_minor', 'issued_at', 'due_at'])) {
                throw new LogicException('Issued merchant statement terms are immutable.');
            }

            if (in_array($previous, [SettlementStatus::Paid, SettlementStatus::CreditSettled, SettlementStatus::Void], true) && $statement->isDirty(['status', 'paid_at', 'received_minor', 'credit_applied_minor', 'credit_allocated_minor', 'credit_settled_at'])) {
                throw new LogicException('Terminal merchant statement settlement evidence is immutable.');
            }

            if ($statement->isDirty('received_minor') && $statement->verifiedReceiptTotal() !== $statement->received_minor) {
                throw new LogicException('Merchant statement received amount must equal verified receipts.');
            }

            if ($statement->isDirty('credit_applied_minor') && ($statement->credit_applied_minor < 0
                || $statement->verifiedCreditTotal() !== $statement->credit_applied_minor
                || $statement->credit_applied_minor + $statement->received_minor > max(0, $statement->commission_minor))) {
                throw new LogicException('Merchant statement credit must equal authorized allocations.');
            }

            if ($statement->isDirty('credit_allocated_minor') && ($statement->credit_allocated_minor < 0
                || $statement->verifiedCreditTotal(asSource: true) !== $statement->credit_allocated_minor
                || $statement->credit_allocated_minor > max(0, -$statement->commission_minor))) {
                throw new LogicException('Merchant credit note must equal authorized allocations.');
            }

            if ($statement->status === SettlementStatus::Void && $previous !== SettlementStatus::Void
                && ($statement->credit_applied_minor !== 0 || $statement->credit_allocated_minor !== 0
                    || $statement->appliedCredits()->withoutOwnerScope()->exists() || $statement->allocatedCredits()->withoutOwnerScope()->exists())) {
                throw new LogicException('Merchant statements with allocated credits cannot be voided.');
            }

            if ($statement->status === SettlementStatus::CreditSettled && $previous !== SettlementStatus::CreditSettled
                && ($previous !== SettlementStatus::Issued || ! $statement->hasConfirmedCreditSettlement())) {
                throw new LogicException('Credit settlement requires issued terms and authorized allocations.');
            }

            if ($statement->status === SettlementStatus::Paid && $previous !== SettlementStatus::Paid
                && ($previous !== SettlementStatus::Issued || ! $statement->hasConfirmedPayment())) {
                throw new LogicException('Merchant statement settlement requires issued terms and valid payment evidence.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => SettlementStatus::class,
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'issued_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'leg_count' => 'integer',
            'received_minor' => 'integer',
            'credit_applied_minor' => 'integer',
            'credit_allocated_minor' => 'integer',
            'credit_settled_at' => 'immutable_datetime',
            'gross_revenue_minor' => 'integer',
            'commission_minor' => 'integer',
            'fee_minor' => 'integer',
            'payout_minor' => 'integer',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function verifiedReceiptTotal(): ?int
    {
        $total = 0;

        foreach ($this->payments()->withoutOwnerScope()->cursor() as $payment) {
            if (! $payment->matchesStatement($this)) {
                return null;
            }

            $total += $payment->amount_minor;
        }

        return $total;
    }

    public function verifiedCreditTotal(bool $asSource = false): ?int
    {
        $total = 0;
        $allocations = $asSource ? $this->allocatedCredits() : $this->appliedCredits();

        foreach ($allocations->withoutOwnerScope()->cursor() as $allocation) {
            if (! $allocation->matchesStatement($this, $asSource)) {
                return null;
            }

            $total += $allocation->amount_minor;
        }

        return $total;
    }

    public function outstandingMinor(): int
    {
        return max(0, $this->commission_minor - $this->received_minor - $this->credit_applied_minor);
    }

    public function availableCreditMinor(): int
    {
        return max(0, -$this->commission_minor - $this->credit_allocated_minor);
    }

    public function hasConfirmedCreditSettlement(): bool
    {
        return $this->status === SettlementStatus::CreditSettled
            && $this->commission_minor > 0
            && $this->credit_applied_minor > 0
            && $this->credit_applied_minor + $this->received_minor === $this->commission_minor
            && $this->paid_at === null
            && $this->credit_settled_at !== null
            && ! $this->credit_settled_at->isFuture()
            && $this->verifiedCreditTotal() === $this->credit_applied_minor
            && $this->verifiedReceiptTotal() === $this->received_minor;
    }

    public function hasConfirmedPayment(): bool
    {
        return $this->status === SettlementStatus::Paid
            && $this->commission_minor > 0
            && $this->received_minor === $this->commission_minor
            && $this->credit_applied_minor === 0
            && $this->verifiedCreditTotal() === 0
            && $this->paid_at !== null
            && ! $this->paid_at->isAfter(CarbonImmutable::now())
            && $this->verifiedReceiptTotal() === $this->received_minor;
    }

    public function toSummary(): MerchantStatementSummary
    {
        return new MerchantStatementSummary(
            id: (string) $this->getKey(),
            siteId: (string) $this->site_id,
            statementNumber: (string) $this->statement_number,
            status: $this->status,
            currency: (string) $this->currency,
            legCount: (int) $this->leg_count,
            grossRevenueMinor: (int) $this->gross_revenue_minor,
            commissionMinor: (int) $this->commission_minor,
            feeMinor: (int) $this->fee_minor,
            payoutMinor: (int) $this->payout_minor,
            issuedAt: $this->issued_at,
            dueAt: $this->due_at,
            paidAt: $this->paid_at,
            receivedMinor: $this->received_minor,
            creditAppliedMinor: $this->credit_applied_minor,
            creditAllocatedMinor: $this->credit_allocated_minor,
            creditSettledAt: $this->credit_settled_at,
        );
    }
}
