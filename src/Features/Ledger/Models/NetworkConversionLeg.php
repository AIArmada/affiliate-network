<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Models;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Database\Factories\NetworkConversionLegFactory;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string|null $canonical_promotion_code_id
 * @property string|null $redemption_evidence_key
 * @property string|null $redemption_reference
 * @property string|null $canonical_tracking_link_id
 * @property string|null $local_order_id
 * @property string|null $source_event_key
 * @property string|null $external_service_evidence_key
 * @property string|null $verified_click_id
 * @property CarbonImmutable|null $verified_clicked_at
 * @property string|null $link_id
 * @property string $offer_id
 * @property PayoutOperator $payout_operator
 * @property string|null $agreement_id
 * @property int|null $agreement_version
 * @property string|null $settlement_responsibility
 * @property int $payment_terms_days
 * @property string|null $managed_program_id
 * @property string|null $participation_grant_id
 * @property CarbonImmutable|null $participation_accepted_at
 * @property string|null $site_id
 * @property string $affiliate_id
 * @property string|null $link_code
 * @property string $idempotency_key
 * @property string|null $parent_leg_id
 * @property int|null $adjustment_sequence
 * @property int $revenue_minor
 * @property string|null $revenue_currency
 * @property int $commission_minor
 * @property string $commission_currency
 * @property int $fee_minor
 * @property int $fee_bp
 * @property int $payout_minor
 * @property int|null $tier_rate_bp
 * @property int|null $tier_min_volume_minor
 * @property string $external_reference
 * @property string $event_type
 * @property LegStatus $status
 * @property string|null $coupon_code
 * @property string|null $sub_id
 * @property string|null $sub_id_2
 * @property string|null $sub_id_3
 * @property string|null $statement_id
 * @property bool $statement_recognized
 * @property int|null $statement_credit_revenue_minor
 * @property int|null $statement_credit_commission_minor
 * @property int|null $statement_credit_fee_minor
 * @property int|null $statement_credit_payout_minor
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable|null $locks_at
 * @property CarbonImmutable|null $locked_at
 * @property CarbonImmutable|null $fulfilled_at
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Model|null $offer
 * @property-read Model|null $site
 */
class NetworkConversionLeg extends Model implements Auditable
{
    use HasCommerceAudit;

    /** @use HasFactory<NetworkConversionLegFactory> */
    use HasFactory;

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

    protected static function ownerViaAffiliateIdentity(): bool
    {
        return true;
    }

    protected static function newFactory(): NetworkConversionLegFactory
    {
        return NetworkConversionLegFactory::new();
    }

    protected $attributes = ['payout_operator' => 'host-manual', 'statement_recognized' => false];

    protected $fillable = [
        'link_id',
        'canonical_tracking_link_id',
        'local_order_id',
        'source_event_key',
        'external_service_evidence_key',
        'verified_click_id',
        'verified_clicked_at',
        'canonical_promotion_code_id',
        'redemption_evidence_key',
        'redemption_reference',
        'offer_id',
        'payout_operator',
        'agreement_id',
        'agreement_version',
        'settlement_responsibility',
        'payment_terms_days',
        'managed_program_id',
        'participation_grant_id',
        'participation_accepted_at',
        'site_id',
        'affiliate_id',
        'link_code',
        'idempotency_key',
        'parent_leg_id',
        'adjustment_sequence',
        'revenue_minor',
        'revenue_currency',
        'commission_minor',
        'commission_currency',
        'fee_minor',
        'fee_bp',
        'payout_minor',
        'tier_rate_bp',
        'tier_min_volume_minor',
        'external_reference',
        'event_type',
        'status',
        'coupon_code',
        'sub_id',
        'sub_id_2',
        'sub_id_3',
        'statement_id',
        'statement_credit_revenue_minor',
        'statement_credit_commission_minor',
        'statement_credit_fee_minor',
        'statement_credit_payout_minor',
        'metadata',
        'locks_at',
        'locked_at',
        'fulfilled_at',
        'occurred_at',
    ];

    public function getTable(): string
    {
        $tables = config('affiliate-network.database.tables', []);
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return $tables['conversion_legs'] ?? $prefix . 'conversion_legs';
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(RelatedModelResolver::resolve('offer'), 'offer_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(RelatedModelResolver::resolve('site'), 'site_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $leg): void {
            if ($leg->isDirty(['affiliate_id', 'site_id', 'offer_id', 'commission_currency', 'payout_minor', 'parent_leg_id', 'occurred_at'])
                && CreatorPayment::query()->withoutOwnerScope()->where('leg_id', $leg->getKey())->exists()) {
                throw new LogicException('Creator payment obligation identity is immutable.');
            }

            if ($leg->isDirty(['statement_credit_revenue_minor', 'statement_credit_commission_minor', 'statement_credit_fee_minor', 'statement_credit_payout_minor'])
                || ($leg->getOriginal('statement_recognized') && ! $leg->statement_recognized)
                || ($leg->getOriginal('statement_recognized') && $leg->isDirty(['site_id', 'revenue_minor', 'revenue_currency', 'commission_minor', 'commission_currency', 'fee_minor', 'payout_minor', 'parent_leg_id', 'adjustment_sequence', 'occurred_at']))) {
                throw new LogicException('Recognized merchant statement amounts are immutable.');
            }

            $originalMetadata = $leg->getOriginal('metadata');
            if ($leg->isDirty('external_service_evidence_key')
                || ($originalMetadata['external_service_evidence'] ?? null) !== ($leg->metadata['external_service_evidence'] ?? null)
                || ($leg->external_service_evidence_key !== null && $leg->isDirty(['affiliate_id', 'site_id', 'offer_id', 'external_reference', 'event_type', 'revenue_minor', 'revenue_currency', 'commission_minor', 'commission_currency', 'fee_minor', 'payout_minor', 'occurred_at', 'link_id', 'coupon_code']))) {
                throw new LogicException('Verified external service evidence and accepted terms are immutable.');
            }

            if (($originalMetadata['source_event_evidence'] ?? null) !== ($leg->metadata['source_event_evidence'] ?? null)
                || ($originalMetadata['source_correction_evidence'] ?? null) !== ($leg->metadata['source_correction_evidence'] ?? null)) {
                throw new LogicException('Verified source evidence is immutable.');
            }

            $originalLocalEvidence = $originalMetadata['local_attribution_evidence'] ?? null;
            $localEvidence = $leg->metadata['local_attribution_evidence'] ?? null;

            if (($originalLocalEvidence !== null && ($originalLocalEvidence !== $localEvidence
                    || ($originalMetadata['attribution_winner'] ?? null) !== ($leg->metadata['attribution_winner'] ?? null)
                    || ($originalMetadata['attribution_decision_reason'] ?? null) !== ($leg->metadata['attribution_decision_reason'] ?? null)))
                || ($originalLocalEvidence === null && $localEvidence !== null
                    && ($leg->local_order_id === null || $leg->getOriginal('status') !== LegStatus::Provisional
                        || ! in_array($leg->status, [LegStatus::Posted, LegStatus::Pending, LegStatus::Superseded], true)))) {
                throw new LogicException('Finalized native attribution evidence is immutable.');
            }

            $originalAgreement = $leg->getOriginal('agreement_id');
            $confirmingAgreement = $originalAgreement === null && $leg->getOriginal('status') === LegStatus::Provisional && in_array($leg->status, [LegStatus::Pending, LegStatus::Posted], true);

            if ($leg->isDirty(['payout_operator', 'participation_grant_id', 'canonical_tracking_link_id', 'local_order_id', 'source_event_key', 'verified_click_id', 'verified_clicked_at', 'canonical_promotion_code_id', 'redemption_evidence_key', 'redemption_reference'])
                || (! $confirmingAgreement && $leg->isDirty(['agreement_id', 'agreement_version', 'settlement_responsibility', 'payment_terms_days']))) {
                throw new LogicException('A conversion cannot change its payout operator, order binding or canonical promotion evidence.');
            }

            if ($leg->participation_grant_id !== null && $leg->isDirty(['affiliate_id', 'managed_program_id', 'offer_id', 'site_id', 'external_reference', 'event_type', 'link_id', 'coupon_code', 'idempotency_key', 'occurred_at'])) {
                throw new LogicException('Delegated conversion identity is immutable.');
            }

            if ($leg->isDirty('participation_accepted_at') && ($leg->participation_grant_id === null || $leg->getOriginal('participation_accepted_at') !== null || $leg->getOriginal('status') !== LegStatus::Provisional || ! in_array($leg->status, [LegStatus::Pending, LegStatus::Posted], true) || $leg->participation_accepted_at === null)) {
                throw new LogicException('Delegated acceptance time can only be recorded once on confirmation.');
            }
        });

        static::deleting(function (self $leg): void {
            if ($leg->external_service_evidence_key !== null || CreatorPayment::query()->withoutOwnerScope()->where('leg_id', $leg->getKey())->exists()) {
                throw new LogicException('A conversion with verified creator payments cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'adjustment_sequence' => 'integer',
            'statement_recognized' => 'boolean',
            'statement_credit_revenue_minor' => 'integer',
            'statement_credit_commission_minor' => 'integer',
            'statement_credit_fee_minor' => 'integer',
            'statement_credit_payout_minor' => 'integer',
            'revenue_minor' => 'integer',
            'commission_minor' => 'integer',
            'fee_minor' => 'integer',
            'fee_bp' => 'integer',
            'payout_minor' => 'integer',
            'tier_rate_bp' => 'integer',
            'tier_min_volume_minor' => 'integer',
            'status' => LegStatus::class,
            'payout_operator' => PayoutOperator::class,
            'agreement_version' => 'integer',
            'payment_terms_days' => 'integer',
            'metadata' => 'array',
            'occurred_at' => 'immutable_datetime',
            'participation_accepted_at' => 'immutable_datetime',
            'verified_clicked_at' => 'immutable_datetime',
            'locks_at' => 'immutable_datetime',
            'locked_at' => 'immutable_datetime',
            'fulfilled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeBillable(Builder $query): Builder
    {
        return $query->where(static fn (Builder $legs): Builder => $legs
            ->where(static fn (Builder $originals): Builder => $originals
                ->where(static fn (Builder $status): Builder => $status->where('status', LegStatus::Posted)
                    ->orWhere(static fn (Builder $recognized): Builder => $recognized->where('status', LegStatus::Reversed)->where('statement_recognized', true)))
                ->where(static fn (Builder $kind): Builder => $kind->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence')))
            ->orWhere(static fn (Builder $credits): Builder => $credits->where('status', LegStatus::Reversed)->whereNotNull('parent_leg_id')
                ->whereNull('adjustment_sequence')->whereNotNull('statement_credit_commission_minor')));
    }

    public function paysOut(): bool
    {
        $status = $this->getAttribute('status');

        return $status instanceof LegStatus && $status->paysOut();
    }

    public function toSnapshot(): NetworkLegSnapshot
    {
        return new NetworkLegSnapshot(
            id: (string) $this->getKey(),
            linkId: $this->link_id,
            canonicalTrackingLinkId: $this->canonical_tracking_link_id,
            verifiedClickId: $this->verified_click_id,
            localOrderId: $this->local_order_id,
            verifiedClickedAt: $this->verified_clicked_at,
            canonicalPromotionCodeId: $this->canonical_promotion_code_id,
            redemptionReference: $this->redemption_reference,
            offerId: (string) $this->offer_id,
            payoutOperator: $this->payout_operator,
            agreementId: $this->agreement_id,
            agreementVersion: $this->agreement_version,
            settlementResponsibility: $this->settlement_responsibility,
            paymentTermsDays: (int) $this->payment_terms_days,
            managedProgramId: $this->managed_program_id,
            participationGrantId: $this->participation_grant_id,
            participationAcceptedAt: $this->participation_accepted_at,
            siteId: $this->site_id,
            affiliateId: (string) $this->affiliate_id,
            linkCode: $this->link_code,
            revenueMinor: (int) $this->revenue_minor,
            revenueCurrency: $this->revenue_currency,
            commissionMinor: (int) $this->commission_minor,
            commissionCurrency: (string) $this->commission_currency,
            feeMinor: (int) $this->fee_minor,
            feeBp: (int) $this->fee_bp,
            payoutMinor: (int) $this->payout_minor,
            tierRateBp: $this->tier_rate_bp,
            tierMinVolumeMinor: $this->tier_min_volume_minor,
            externalReference: (string) $this->external_reference,
            eventType: (string) $this->event_type,
            status: $this->status,
            locksAt: $this->locks_at,
            lockedAt: $this->locked_at,
            fulfilledAt: $this->fulfilled_at,
            statementId: $this->statement_id,
            couponCode: $this->coupon_code,
            subId: $this->sub_id,
            subId2: $this->sub_id_2,
            subId3: $this->sub_id_3,
            metadata: $this->metadata ?? [],
            occurredAt: $this->occurred_at,
        );
    }
}
