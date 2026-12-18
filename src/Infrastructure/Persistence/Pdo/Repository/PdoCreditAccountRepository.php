<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\CreditPayment;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoCreditAccountRepository implements CreditAccountRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(TenantId $tenantId, Uuid $creditAccountId): ?CreditAccount
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM credit_accounts WHERE tenant_id = :tenant_id AND id = :id LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'id' => $creditAccountId->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($tenantId, $row) : null;
    }

    public function findBySaleId(TenantId $tenantId, Uuid $saleId): ?CreditAccount
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM credit_accounts WHERE tenant_id = :tenant_id AND sale_id = :sale_id LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'sale_id' => $saleId->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($tenantId, $row) : null;
    }

    public function findByTenant(
        TenantId $tenantId,
        ?CreditStatus $status = null,
        ?Uuid $customerId = null,
        int $limit = 100,
        int $offset = 0,
    ): array {
        $where = ['tenant_id = :tenant_id'];
        $params = ['tenant_id' => $tenantId->value()];

        if ($status !== null && $status !== CreditStatus::OVERDUE) {
            $where[] = 'status = :status';
            $params['status'] = $status->value;
        } elseif ($status === CreditStatus::OVERDUE) {
            $where[] = 'balance_usd_cents > 0';
        }

        if ($customerId !== null) {
            $where[] = 'customer_id = :customer_id';
            $params['customer_id'] = $customerId->value;
        }

        $sql = 'SELECT * FROM credit_accounts WHERE ' . implode(' AND ', $where) . ' ORDER BY due_date ASC LIMIT :limit OFFSET :offset';
        $stmt = RowHydrator::prepare($this->pdo, $sql);

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $accounts = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $accounts[] = $this->hydrate($tenantId, $row);
        }

        return $accounts;
    }

    public function save(CreditAccount $account): void
    {
        $existing = $this->findById($account->tenantId(), $account->id());

        if ($existing === null) {
            $sql = <<<'SQL'
                INSERT INTO credit_accounts (
                    id, tenant_id, sale_id, customer_id, original_usd_cents, balance_usd_cents, due_date, status, created_at
                ) VALUES (
                    :id, :tenant_id, :sale_id, :customer_id, :original_usd_cents, :balance_usd_cents, :due_date, :status, :created_at
                )
            SQL;

            RowHydrator::prepare($this->pdo, $sql)->execute([
                'id' => $account->id()->value,
                'tenant_id' => $account->tenantId()->value(),
                'sale_id' => $account->saleId()->value,
                'customer_id' => $account->customerId()->value,
                'original_usd_cents' => $account->originalAmountUsd()->amountCents,
                'balance_usd_cents' => $account->balanceUsd()->amountCents,
                'due_date' => $account->dueDate()->format(DateTimeInterface::ATOM),
                'status' => $account->storedStatus()->value,
                'created_at' => $account->createdAt()->format(DateTimeInterface::ATOM),
            ]);
        } else {
            $sql = <<<'SQL'
                UPDATE credit_accounts SET
                    balance_usd_cents = :balance_usd_cents,
                    status = :status
                WHERE tenant_id = :tenant_id AND id = :id
            SQL;

            RowHydrator::prepare($this->pdo, $sql)->execute([
                'balance_usd_cents' => $account->balanceUsd()->amountCents,
                'status' => $account->storedStatus()->value,
                'tenant_id' => $account->tenantId()->value(),
                'id' => $account->id()->value,
            ]);
        }

        $existingPaymentIds = [];
        $checkStmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT id FROM credit_payments WHERE tenant_id = :tenant_id AND credit_account_id = :account_id',
        );
        $checkStmt->execute([
            'tenant_id' => $account->tenantId()->value(),
            'account_id' => $account->id()->value,
        ]);

        while (is_array($pRow = $checkStmt->fetch(PDO::FETCH_ASSOC))) {
            $existingPaymentIds[RowHydrator::string($pRow, 'id')] = true;
        }

        $insertPayment = RowHydrator::prepare($this->pdo, <<<'SQL'
            INSERT INTO credit_payments (
                id, tenant_id, credit_account_id, method, currency, amount_cents,
                applied_rate_scaled, applied_usd_cents, recorded_by_user_id, paid_at, reference
            ) VALUES (
                :id, :tenant_id, :credit_account_id, :method, :currency, :amount_cents,
                :applied_rate_scaled, :applied_usd_cents, :recorded_by_user_id, :paid_at, :reference
            )
        SQL);

        foreach ($account->payments() as $payment) {
            if (isset($existingPaymentIds[$payment->id->value])) {
                continue;
            }

            $insertPayment->execute([
                'id' => $payment->id->value,
                'tenant_id' => $account->tenantId()->value(),
                'credit_account_id' => $account->id()->value,
                'method' => $payment->method->value,
                'currency' => $payment->amountPaid->currency->value,
                'amount_cents' => $payment->amountPaid->amountCents,
                'applied_rate_scaled' => $payment->appliedRate->rateScaled,
                'applied_usd_cents' => $payment->appliedUsd->amountCents,
                'recorded_by_user_id' => $payment->recordedByUserId->value,
                'paid_at' => $payment->paidAt->format(DateTimeInterface::ATOM),
                'reference' => $payment->reference,
            ]);
        }
    }

    public function deleteBySaleId(TenantId $tenantId, Uuid $saleId): void
    {
        RowHydrator::prepare(
            $this->pdo,
            'DELETE FROM credit_accounts WHERE tenant_id = :tenant_id AND sale_id = :sale_id',
        )->execute([
            'tenant_id' => $tenantId->value(),
            'sale_id' => $saleId->value,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(TenantId $tenantId, array $row): CreditAccount
    {
        $accountId = Uuid::fromString(RowHydrator::string($row, 'id'));

        $pStmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM credit_payments WHERE tenant_id = :tenant_id AND credit_account_id = :account_id ORDER BY paid_at ASC',
        );
        $pStmt->execute([
            'tenant_id' => $tenantId->value(),
            'account_id' => $accountId->value,
        ]);

        $payments = [];

        while (is_array($pRow = $pStmt->fetch(PDO::FETCH_ASSOC))) {
            $currency = Currency::from(RowHydrator::string($pRow, 'currency'));
            $payments[] = new CreditPayment(
                id: Uuid::fromString(RowHydrator::string($pRow, 'id')),
                method: PaymentMethod::from(RowHydrator::string($pRow, 'method')),
                amountPaid: new Money(RowHydrator::int($pRow, 'amount_cents'), $currency),
                appliedRate: new ExchangeRate(RowHydrator::int($pRow, 'applied_rate_scaled')),
                appliedUsd: Money::usd(RowHydrator::int($pRow, 'applied_usd_cents')),
                recordedByUserId: Uuid::fromString(RowHydrator::string($pRow, 'recorded_by_user_id')),
                paidAt: RowHydrator::dateTime($pRow, 'paid_at'),
                reference: RowHydrator::nullableString($pRow, 'reference'),
            );
        }

        return new CreditAccount(
            id: $accountId,
            tenantId: $tenantId,
            saleId: Uuid::fromString(RowHydrator::string($row, 'sale_id')),
            customerId: Uuid::fromString(RowHydrator::string($row, 'customer_id')),
            originalAmountUsd: Money::usd(RowHydrator::int($row, 'original_usd_cents')),
            balanceUsd: Money::usd(RowHydrator::int($row, 'balance_usd_cents')),
            dueDate: RowHydrator::dateTime($row, 'due_date'),
            status: CreditStatus::from(RowHydrator::string($row, 'status')),
            payments: $payments,
            createdAt: RowHydrator::dateTime($row, 'created_at'),
        );
    }
}
