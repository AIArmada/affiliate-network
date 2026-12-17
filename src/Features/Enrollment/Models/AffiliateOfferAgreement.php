<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Models;

use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementResponsibility;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\AgreementTerms;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $offer_id
 * @property string $affiliate_id
 * @property int $version
 * @property AgreementStatus $status
 * @property int|null $rate_base_bp
 * @property int|null $rate_fixed_minor
 * @property int|null $network_fee_bp
 * @property string|null $currency
 * @property array<int, array<string, mixed>>|null $volume_tiers
 * @property PayoutOperator $settlement_operator
 * @property SettlementResponsibility $settlement_responsibility
 * @property int $payment_terms_days
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property CarbonImmutable $proposed_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $terminated_at
 * @property string|null $termination_reason
 * @property string|null $renewed_from_id
 * @property string|null $superseded_by_id
 * @property string|null $notes
 * @property string|null $proposed_by
 * @property string|null $accepted_by
 * @property string|null $rejected_by
 * @property string|null $terminated_by
 */
class AffiliateOfferAgreement extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasUuids;
    use LogsCommerceActivity;
    use ScopesByBelongsToOwner;

    protected static function ownerViaRelation(): string
    {
        return 'offer.site';
    }

    protected static function ownerTableConfigKey(): string
    {
        return 'affiliate-network.owner';
    }

    protected $fillable = [
        'offer_id',
        'affiliate_id',
        'version',
        'status',
        'rate_base_bp',
        'rate_fixed_minor',
        'network_fee_bp',
        'currency',
        'volume_tiers',
        'settlement_operator',
        'settlement_responsibility',
        'payment_terms_days',
        'starts_at',
        'ends_at',
        'proposed_at',
        'accepted_at',
        'terminated_at',
        'termination_reason',
        'renewed_from_id',
        'superseded_by_id',
        'notes',
        'proposed_by',
        'accepted_by',
        'rejected_by',
        'terminated_by',
    ];

    public function getTable(): string
    {
        $tables = config('affiliate-network.database.tables', []);
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return $tables['offer_agreements'] ?? $prefix . 'offer_agreements';
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(RelatedModelResolver::resolve('offer'), 'offer_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function renewedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewed_from_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $agreement): void {
            $immutable = ['offer_id', 'affiliate_id', 'version', 'rate_base_bp', 'rate_fixed_minor', 'network_fee_bp', 'currency', 'volume_tiers', 'settlement_operator', 'settlement_responsibility', 'payment_terms_days', 'starts_at', 'ends_at', 'proposed_at', 'renewed_from_id', 'notes', 'proposed_by'];

            if ($agreement->isDirty($immutable) || $agreement->isDirty('accepted_at') && $agreement->getOriginal('accepted_at') !== null) {
                throw new LogicException('Commercial agreement version terms are immutable.');
            }

            if ($agreement->isDirty('accepted_by') && $agreement->getOriginal('accepted_at') !== null) {
                throw new LogicException('Accepted commercial agreement actor is immutable.');
            }

            if ($agreement->isDirty('rejected_by') && $agreement->getOriginal('rejected_by') !== null) {
                throw new LogicException('Rejected commercial agreement actor is immutable.');
            }

            if ($agreement->isDirty('terminated_by') && $agreement->getOriginal('terminated_at') !== null) {
                throw new LogicException('Terminated commercial agreement actor is immutable.');
            }

            if ($agreement->isDirty('superseded_by_id') && $agreement->getOriginal('superseded_by_id') !== null) {
                throw new LogicException('Commercial agreement supersession cannot be reassigned.');
            }

            if ($agreement->isDirty('terminated_at') && $agreement->getOriginal('terminated_at') !== null) {
                throw new LogicException('Commercial agreement termination is final.');
            }
        });

        static::deleting(function (self $agreement): void {
            if ($agreement->accepted_at !== null) {
                throw new LogicException('Accepted commercial agreement versions cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'status' => AgreementStatus::class,
            'rate_base_bp' => 'integer',
            'rate_fixed_minor' => 'integer',
            'network_fee_bp' => 'integer',
            'volume_tiers' => 'array',
            'settlement_operator' => PayoutOperator::class,
            'settlement_responsibility' => SettlementResponsibility::class,
            'payment_terms_days' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'proposed_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'terminated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function effectiveStart(): ?CarbonImmutable
    {
        if ($this->accepted_at === null) {
            return null;
        }

        return $this->starts_at !== null && $this->starts_at->gt($this->accepted_at) ? $this->starts_at : $this->accepted_at;
    }

    public function wasCancelledBeforeStart(): bool
    {
        return $this->accepted_at !== null && $this->starts_at !== null && $this->starts_at->gt($this->accepted_at)
            && $this->terminated_at !== null && $this->terminated_at->lt($this->starts_at);
    }

    public function isEffectiveAt(CarbonImmutable $at): bool
    {
        if ($this->accepted_at === null || in_array($this->status, [AgreementStatus::Proposed, AgreementStatus::Rejected], true)) {
            return false;
        }

        $starts = $this->effectiveStart();

        if ($starts === null || $at->lt($starts)) {
            return false;
        }

        if ($this->ends_at !== null && $at->gt($this->ends_at)) {
            return false;
        }

        return ! ($this->terminated_at !== null && $at->gte($this->terminated_at));
    }

    public function toTerms(): AgreementTerms
    {
        return new AgreementTerms(
            agreementId: (string) $this->getKey(),
            version: (int) $this->version,
            rateBaseBp: $this->rate_base_bp,
            rateFixedMinor: $this->rate_fixed_minor,
            networkFeeBp: $this->network_fee_bp,
            currency: $this->currency,
            volumeTiers: $this->volume_tiers,
            startsAt: $this->starts_at,
            endsAt: $this->ends_at,
            settlementOperator: $this->settlement_operator,
            settlementResponsibility: $this->settlement_responsibility,
            paymentTermsDays: (int) $this->payment_terms_days,
        );
    }

    /** @return array<string, mixed> */
    public function toSnapshot(): array
    {
        return [
            'id' => (string) $this->getKey(),
            'version' => (int) $this->version,
            'status' => $this->status->value,
            'rate_base_bp' => $this->rate_base_bp,
            'rate_fixed_minor' => $this->rate_fixed_minor,
            'network_fee_bp' => $this->network_fee_bp,
            'currency' => $this->currency,
            'volume_tiers' => $this->volume_tiers,
            'settlement_operator' => $this->settlement_operator->value,
            'settlement_responsibility' => $this->settlement_responsibility->value,
            'payment_terms_days' => (int) $this->payment_terms_days,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'terminated_at' => $this->terminated_at?->toIso8601String(),
        ];
    }
}
