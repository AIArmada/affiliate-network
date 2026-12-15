<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\MerchantPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;

final class RecordMerchantPayment
{
    public function __construct(
        private readonly SitesApi $sites,
        private readonly FulfillConversionLeg $fulfillConversionLeg,
        private readonly ?MerchantPaymentVerifier $verifier = null,
    ) {}

    public function execute(string $statementId, string $paymentReference): MerchantStatement
    {
        $paymentReference = mb_trim($paymentReference);

        if ($paymentReference === '' || mb_strlen($paymentReference) > 255) {
            throw new InvalidArgumentException('A nonempty payment reference of at most 255 characters is required.');
        }

        $connection = (new MerchantStatement)->getConnection();

        if ($connection !== (new NetworkConversionLeg)->getConnection() || $connection !== (new MerchantPayment)->getConnection()) {
            throw new LogicException('Merchant statement operations require a shared database connection.');
        }

        $preview = MerchantStatement::ownerScopeConfig()->enabled
            ? OwnerWriteGuard::findOrFailForOwner(MerchantStatement::class, $statementId)
            : MerchantStatement::query()->findOrFail($statementId);
        $payment = $preview->status === SettlementStatus::Issued
            && ! $preview->payments()->withoutOwnerScope()->where('reference', $paymentReference)->exists()
            ? $this->verifier?->verify($preview->toSummary(), $paymentReference)
            : null;

        try {
            $statement = $connection->transaction(function () use ($statementId, $paymentReference, $payment): MerchantStatement {
                $statement = MerchantStatement::ownerScopeConfig()->enabled
                    ? OwnerWriteGuard::findOrFailForOwner(MerchantStatement::class, $statementId, lockForUpdate: true)
                    : MerchantStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();

                $received = $statement->verifiedReceiptTotal();

                if ($received === null || $received !== $statement->received_minor
                    || $statement->verifiedCreditTotal() !== $statement->credit_applied_minor
                    || ($statement->status === SettlementStatus::Paid && ! $statement->hasConfirmedPayment())
                    || ($statement->status === SettlementStatus::CreditSettled && ! $statement->hasConfirmedCreditSettlement())) {
                    throw new InvalidArgumentException('Recorded settlement lacks independent payment confirmation.');
                }

                $existing = $statement->payments()->withoutOwnerScope()->where('reference', $paymentReference)->first();

                if ($existing !== null) {
                    if ($payment !== null && ($payment->statementId !== $statement->id
                        || $payment->siteId !== $statement->site_id
                        || $payment->reference !== $existing->reference
                        || $payment->currency !== $existing->currency
                        || $payment->amountMinor !== $existing->amount_minor
                        || ! hash_equals($payment->key(), $existing->confirmation_key)
                        || $payment->confirmedAt->timestamp !== $existing->confirmed_at->timestamp)) {
                        throw new InvalidArgumentException('Payment reference conflicts with the recorded settlement.');
                    }

                    return $statement;
                }

                if (in_array($statement->status, [SettlementStatus::Paid, SettlementStatus::CreditSettled], true)) {
                    throw new InvalidArgumentException('Payment reference conflicts with the recorded settlement.');
                }

                if ($statement->status !== SettlementStatus::Issued) {
                    throw new InvalidArgumentException('Only issued statements can receive payments.');
                }

                if ($payment === null
                    || $payment->statementId !== $statement->id
                    || $payment->siteId !== $statement->site_id
                    || $payment->reference !== $paymentReference
                    || $payment->currency !== $statement->currency
                    || $payment->amountMinor <= 0
                    || $payment->amountMinor > $statement->outstandingMinor()
                    || mb_trim($payment->provider) === ''
                    || mb_strlen($payment->provider) > 255
                    || mb_trim($payment->transactionId) === ''
                    || mb_strlen($payment->transactionId) > 255
                    || $payment->confirmedAt->isAfter(CarbonImmutable::now())) {
                    throw new InvalidArgumentException('Independent payment confirmation matching the statement is required.');
                }

                if (MerchantPayment::query()->withoutOwnerScope()->where('confirmation_key', $payment->key())->exists()) {
                    throw new InvalidArgumentException('Payment confirmation is already allocated to another statement.');
                }

                $receipt = MerchantPayment::create([
                    'statement_id' => $statement->id,
                    'site_id' => $statement->site_id,
                    'currency' => $payment->currency,
                    'amount_minor' => $payment->amountMinor,
                    'reference' => $paymentReference,
                    'provider' => $payment->provider,
                    'transaction_id' => $payment->transactionId,
                    'confirmation_key' => $payment->key(),
                    'confirmed_at' => $payment->confirmedAt,
                ]);

                if (! $receipt->exists) {
                    throw new LogicException('Payment confirmation persistence was cancelled.');
                }

                $received += $payment->amountMinor;
                $settled = $received + $statement->credit_applied_minor === $statement->commission_minor;
                $paid = $settled && $statement->credit_applied_minor === 0;

                if (! $statement->forceFill([
                    'received_minor' => $received,
                    'status' => $paid ? SettlementStatus::Paid : ($settled ? SettlementStatus::CreditSettled : SettlementStatus::Issued),
                    'paid_at' => $paid ? $statement->payments()->withoutOwnerScope()->orderByDesc('confirmed_at')->firstOrFail()->confirmed_at : null,
                    'credit_settled_at' => $settled && ! $paid ? CarbonImmutable::now() : null,
                ])->save()) {
                    throw new LogicException('Payment confirmation persistence was cancelled.');
                }

                return $statement;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new InvalidArgumentException('Payment confirmation is already allocated to another statement.', previous: $exception);
        }

        if ($statement->hasConfirmedPayment()) {
            $this->fulfillAttachedLegs($statement);
        }

        return $statement->refresh();
    }

    private function fulfillAttachedLegs(MerchantStatement $statement): void
    {
        $site = $this->sites->findByIdUnscoped((string) $statement->site_id);

        if ($site === null || ! $site->requireSettledForPayout) {
            return;
        }

        $ids = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('statement_id', $statement->getKey())
            ->where('site_id', $statement->site_id)
            ->where('status', LegStatus::Posted)
            ->where('payout_operator', PayoutOperator::AffiliateLedger)
            ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
            ->whereNull('fulfilled_at')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        foreach ($ids as $id) {
            $this->fulfillConversionLeg->execute($id);
        }
    }
}
