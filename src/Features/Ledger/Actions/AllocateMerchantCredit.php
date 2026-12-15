<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\MerchantCreditAuthorization;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantCreditAllocation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;

final readonly class AllocateMerchantCredit
{
    public function __construct(private ?MerchantCreditAuthorization $authorization = null) {}

    public function execute(string $creditId, string $statementId, int $amountMinor, string $reference): MerchantStatement
    {
        $reference = mb_trim($reference);

        if ($creditId === $statementId || $amountMinor <= 0 || $reference === '' || mb_strlen($reference) > 255) {
            throw new InvalidArgumentException('Credit allocation requires distinct statements, a positive amount and an authorization reference.');
        }

        $connection = (new MerchantStatement)->getConnection();

        if ($connection !== (new MerchantCreditAllocation)->getConnection()) {
            throw new LogicException('Merchant credit allocation requires a shared database connection.');
        }

        $credit = $this->findStatement($creditId);
        $statement = $this->findStatement($statementId);
        $existing = MerchantCreditAllocation::query()->withoutOwnerScope()->where('reference', $reference)->first();

        $creditPreview = $credit->toSummary();
        $statementPreview = $statement->toSummary();
        $creditOwner = [$credit->owner_type, $credit->owner_id];
        $statementOwner = [$statement->owner_type, $statement->owner_id];
        $authorized = false;

        if ($existing === null) {
            $this->assertTerms($credit, $statement);

            if ($this->authorization?->authorize($creditPreview, $statementPreview, $amountMinor, $reference) !== true) {
                throw new InvalidArgumentException('Merchant credit allocation requires independent authorization.');
            }

            $authorized = true;
        }

        try {
            return $connection->transaction(function () use ($creditId, $statementId, $amountMinor, $reference, $authorized, $creditPreview, $statementPreview, $creditOwner, $statementOwner): MerchantStatement {
                $ids = [$creditId, $statementId];
                sort($ids, SORT_STRING);
                $locked = [];

                foreach ($ids as $id) {
                    $locked[$id] = $this->findStatement($id, true);
                }

                $credit = $locked[$creditId];
                $statement = $locked[$statementId];
                $existing = MerchantCreditAllocation::query()->withoutOwnerScope()->where('reference', $reference)->first();

                if ($existing !== null) {
                    if ($existing->credit_statement_id !== $creditId || $existing->statement_id !== $statementId
                        || $existing->amount_minor !== $amountMinor || ! $existing->matchesStatement($statement, false)
                        || $credit->verifiedCreditTotal(asSource: true) !== $credit->credit_allocated_minor
                        || $statement->verifiedCreditTotal() !== $statement->credit_applied_minor) {
                        throw new InvalidArgumentException('Credit authorization reference conflicts with the recorded allocation.');
                    }

                    return $statement;
                }

                $this->assertTerms($credit, $statement);

                if (! $authorized || json_encode($credit->toSummary(), JSON_THROW_ON_ERROR) !== json_encode($creditPreview, JSON_THROW_ON_ERROR)
                    || json_encode($statement->toSummary(), JSON_THROW_ON_ERROR) !== json_encode($statementPreview, JSON_THROW_ON_ERROR)
                    || [$credit->owner_type, $credit->owner_id] !== $creditOwner
                    || [$statement->owner_type, $statement->owner_id] !== $statementOwner) {
                    throw new InvalidArgumentException('Merchant credit authorization no longer matches the locked statements.');
                }

                if ($credit->verifiedCreditTotal(asSource: true) !== $credit->credit_allocated_minor
                    || $statement->verifiedCreditTotal() !== $statement->credit_applied_minor
                    || $statement->verifiedReceiptTotal() !== $statement->received_minor
                    || $credit->received_minor !== 0
                    || $credit->credit_applied_minor !== 0
                    || $statement->credit_allocated_minor !== 0
                    || $amountMinor > $credit->availableCreditMinor()
                    || $amountMinor > $statement->outstandingMinor()) {
                    throw new InvalidArgumentException('Credit allocation exceeds verified available credit or outstanding receivable.');
                }

                $allocation = MerchantCreditAllocation::create([
                    'credit_statement_id' => $creditId,
                    'statement_id' => $statementId,
                    'site_id' => $statement->site_id,
                    'currency' => $statement->currency,
                    'amount_minor' => $amountMinor,
                    'reference' => $reference,
                    'authorized_at' => CarbonImmutable::now(),
                ]);

                if (! $allocation->exists) {
                    throw new LogicException('Merchant credit allocation persistence was cancelled.');
                }

                if (! $credit->forceFill(['credit_allocated_minor' => $credit->credit_allocated_minor + $amountMinor])->save()) {
                    throw new LogicException('Merchant credit allocation persistence was cancelled.');
                }

                $settled = $amountMinor === $statement->outstandingMinor();

                if (! $statement->forceFill([
                    'credit_applied_minor' => $statement->credit_applied_minor + $amountMinor,
                    'status' => $settled ? SettlementStatus::CreditSettled : SettlementStatus::Issued,
                    'credit_settled_at' => $settled ? CarbonImmutable::now() : null,
                ])->save()) {
                    throw new LogicException('Merchant credit allocation persistence was cancelled.');
                }

                return $statement->refresh();
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new InvalidArgumentException('Credit authorization reference conflicts with the recorded allocation.', previous: $exception);
        }
    }

    private function findStatement(string $id, bool $lock = false): MerchantStatement
    {
        if (MerchantStatement::ownerScopeConfig()->enabled) {
            return OwnerWriteGuard::findOrFailForOwner(MerchantStatement::class, $id, lockForUpdate: $lock);
        }

        $query = MerchantStatement::query();

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }

    private function assertTerms(MerchantStatement $credit, MerchantStatement $statement): void
    {
        if ($credit->status !== SettlementStatus::Issued || $statement->status !== SettlementStatus::Issued
            || $credit->commission_minor >= 0 || $statement->commission_minor <= 0
            || $credit->site_id !== $statement->site_id || $credit->currency !== $statement->currency
            || $credit->owner_type !== $statement->owner_type || $credit->owner_id !== $statement->owner_id) {
            throw new InvalidArgumentException('Credit allocation requires issued credit and receivable terms for the same merchant, owner and currency.');
        }
    }
}
