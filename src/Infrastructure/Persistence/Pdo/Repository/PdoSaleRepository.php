<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeImmutable;
use DateTimeInterface;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Sales\Entity\Payment;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Sales\Entity\SaleItem;
use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Sales\ValueObject\SaleStatus;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;
use RuntimeException;

final readonly class PdoSaleRepository implements SaleRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(TenantId $tenantId, Uuid $saleId): ?Sale
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM sales WHERE tenant_id = :tenant_id AND id = :id LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'id' => $saleId->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($tenantId, $row) : null;
    }

    public function findByTenant(TenantId $tenantId, ?DateRange $range = null, int $limit = 50, int $offset = 0): array
    {
        $where = ['tenant_id = :tenant_id'];
        $params = ['tenant_id' => $tenantId->value()];

        if ($range !== null) {
            $where[] = 'created_at >= :from_date AND created_at <= :to_date';
            $params['from_date'] = $range->from->format(DateTimeInterface::ATOM);
            $params['to_date'] = $range->to->format(DateTimeInterface::ATOM);
        }

        $sql = 'SELECT * FROM sales WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT :limit OFFSET :offset';
        $stmt = RowHydrator::prepare($this->pdo, $sql);

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $sales = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $sales[] = $this->hydrate($tenantId, $row);
        }

        return $sales;
    }

    public function findTopSellingProductIds(TenantId $tenantId, int $daysWindow = 30, int $limit = 30): array
    {
        $since = (new DateTimeImmutable())->modify(sprintf('-%d days', max(1, $daysWindow)))->format(DateTimeInterface::ATOM);

        $sql = <<<'SQL'
            SELECT si.tenant_product_id, SUM(si.quantity) AS total_qty
            FROM sale_items si
            INNER JOIN sales s ON s.id = si.sale_id AND s.tenant_id = si.tenant_id
            WHERE si.tenant_id = :tenant_id
              AND s.status = :status
              AND s.created_at >= :since
            GROUP BY si.tenant_product_id
            ORDER BY total_qty DESC
            LIMIT :limit
        SQL;

        $stmt = RowHydrator::prepare($this->pdo, $sql);
        $stmt->bindValue(':tenant_id', $tenantId->value());
        $stmt->bindValue(':status', SaleStatus::COMPLETED->value);
        $stmt->bindValue(':since', $since);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $ids = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $ids[] = Uuid::fromString(RowHydrator::string($row, 'tenant_product_id'));
        }

        return $ids;
    }

    public function nextInvoiceNumber(TenantId $tenantId): string
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT COUNT(*) AS cnt FROM sales WHERE tenant_id = :tenant_id');
        $stmt->execute(['tenant_id' => $tenantId->value()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $next = (is_array($row) ? RowHydrator::int($row, 'cnt') : 0) + 1;

        return sprintf('FAC-%06d', $next);
    }

    public function save(Sale $sale): void
    {
        $existing = $this->findById($sale->tenantId(), $sale->id());

        if ($existing === null) {
            $sql = <<<'SQL'
                INSERT INTO sales (
                    id, tenant_id, seller_user_id, customer_id, invoice_number,
                    applied_rate_scaled, total_usd_cents, total_ves_cents, total_cost_usd_cents,
                    paid_usd_cents, credit_usd_cents, change_usd_cents,
                    status, created_at, voided_at, voided_by_user_id, void_reason
                ) VALUES (
                    :id, :tenant_id, :seller_user_id, :customer_id, :invoice_number,
                    :applied_rate_scaled, :total_usd_cents, :total_ves_cents, :total_cost_usd_cents,
                    :paid_usd_cents, :credit_usd_cents, :change_usd_cents,
                    :status, :created_at, :voided_at, :voided_by_user_id, :void_reason
                )
            SQL;

            RowHydrator::prepare($this->pdo, $sql)->execute([
                'id' => $sale->id()->value,
                'tenant_id' => $sale->tenantId()->value(),
                'seller_user_id' => $sale->sellerUserId()->value,
                'customer_id' => $sale->customerId()?->value,
                'invoice_number' => $sale->invoiceNumber(),
                'applied_rate_scaled' => $sale->appliedRate()->rateScaled,
                'total_usd_cents' => $sale->totalUsd()->amountCents,
                'total_ves_cents' => $sale->totalVes()->amountCents,
                'total_cost_usd_cents' => $sale->totalCostUsd()->amountCents,
                'paid_usd_cents' => $sale->paidUsd()->amountCents,
                'credit_usd_cents' => $sale->creditUsd()->amountCents,
                'change_usd_cents' => $sale->changeUsd()->amountCents,
                'status' => $sale->status()->value,
                'created_at' => $sale->createdAt()->format(DateTimeInterface::ATOM),
                'voided_at' => $sale->voidedAt()?->format(DateTimeInterface::ATOM),
                'voided_by_user_id' => $sale->voidedByUserId()?->value,
                'void_reason' => $sale->voidReason(),
            ]);

            $itemStmt = RowHydrator::prepare($this->pdo, <<<'SQL'
                INSERT INTO sale_items (
                    id, tenant_id, sale_id, tenant_product_id, sku_snapshot,
                    product_name_snapshot, quantity, unit_cost_usd_cents, unit_price_usd_cents, unit_price_ves_cents
                ) VALUES (
                    :id, :tenant_id, :sale_id, :tenant_product_id, :sku_snapshot,
                    :product_name_snapshot, :quantity, :unit_cost_usd_cents, :unit_price_usd_cents, :unit_price_ves_cents
                )
            SQL);

            foreach ($sale->items() as $item) {
                $itemStmt->execute([
                    'id' => $item->id->value,
                    'tenant_id' => $sale->tenantId()->value(),
                    'sale_id' => $sale->id()->value,
                    'tenant_product_id' => $item->tenantProductId->value,
                    'sku_snapshot' => $item->skuSnapshot->value,
                    'product_name_snapshot' => $item->productNameSnapshot,
                    'quantity' => $item->quantity,
                    'unit_cost_usd_cents' => $item->unitCostUsd->amountCents,
                    'unit_price_usd_cents' => $item->unitPriceUsd->amountCents,
                    'unit_price_ves_cents' => $item->unitPriceVes->amountCents,
                ]);
            }

            $payStmt = RowHydrator::prepare($this->pdo, <<<'SQL'
                INSERT INTO payments (
                    id, tenant_id, sale_id, method, currency, amount_cents, equivalent_usd_cents, reference
                ) VALUES (
                    :id, :tenant_id, :sale_id, :method, :currency, :amount_cents, :equivalent_usd_cents, :reference
                )
            SQL);

            foreach ($sale->payments() as $payment) {
                $payStmt->execute([
                    'id' => $payment->id->value,
                    'tenant_id' => $sale->tenantId()->value(),
                    'sale_id' => $sale->id()->value,
                    'method' => $payment->method->value,
                    'currency' => $payment->amount->currency->value,
                    'amount_cents' => $payment->amount->amountCents,
                    'equivalent_usd_cents' => $payment->equivalentUsd->amountCents,
                    'reference' => $payment->reference,
                ]);
            }

            return;
        }

        $sql = <<<'SQL'
            UPDATE sales SET
                status = :status,
                voided_at = :voided_at,
                voided_by_user_id = :voided_by_user_id,
                void_reason = :void_reason
            WHERE tenant_id = :tenant_id AND id = :id
        SQL;

        RowHydrator::prepare($this->pdo, $sql)->execute([
            'status' => $sale->status()->value,
            'voided_at' => $sale->voidedAt()?->format(DateTimeInterface::ATOM),
            'voided_by_user_id' => $sale->voidedByUserId()?->value,
            'void_reason' => $sale->voidReason(),
            'tenant_id' => $sale->tenantId()->value(),
            'id' => $sale->id()->value,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(TenantId $tenantId, array $row): Sale
    {
        $saleId = Uuid::fromString(RowHydrator::string($row, 'id'));

        $itemStmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM sale_items WHERE tenant_id = :tenant_id AND sale_id = :sale_id',
        );
        $itemStmt->execute([
            'tenant_id' => $tenantId->value(),
            'sale_id' => $saleId->value,
        ]);

        $items = [];

        while (is_array($itemRow = $itemStmt->fetch(PDO::FETCH_ASSOC))) {
            $items[] = new SaleItem(
                id: Uuid::fromString(RowHydrator::string($itemRow, 'id')),
                tenantProductId: Uuid::fromString(RowHydrator::string($itemRow, 'tenant_product_id')),
                skuSnapshot: Sku::fromString(RowHydrator::string($itemRow, 'sku_snapshot')),
                productNameSnapshot: RowHydrator::string($itemRow, 'product_name_snapshot'),
                quantity: RowHydrator::int($itemRow, 'quantity'),
                unitCostUsd: Money::usd(RowHydrator::int($itemRow, 'unit_cost_usd_cents')),
                unitPriceUsd: Money::usd(RowHydrator::int($itemRow, 'unit_price_usd_cents')),
                unitPriceVes: Money::ves(RowHydrator::int($itemRow, 'unit_price_ves_cents')),
            );
        }

        if ($items === []) {
            throw new RuntimeException(sprintf('Venta corrupta sin items: %s', $saleId->value));
        }

        $payStmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM payments WHERE tenant_id = :tenant_id AND sale_id = :sale_id',
        );
        $payStmt->execute([
            'tenant_id' => $tenantId->value(),
            'sale_id' => $saleId->value,
        ]);

        $payments = [];

        while (is_array($payRow = $payStmt->fetch(PDO::FETCH_ASSOC))) {
            $currency = Currency::from(RowHydrator::string($payRow, 'currency'));
            $payments[] = new Payment(
                id: Uuid::fromString(RowHydrator::string($payRow, 'id')),
                method: PaymentMethod::from(RowHydrator::string($payRow, 'method')),
                amount: new Money(RowHydrator::int($payRow, 'amount_cents'), $currency),
                equivalentUsd: Money::usd(RowHydrator::int($payRow, 'equivalent_usd_cents')),
                reference: RowHydrator::nullableString($payRow, 'reference'),
            );
        }

        if ($payments === []) {
            throw new RuntimeException(sprintf('Venta corrupta sin pagos: %s', $saleId->value));
        }

        $customerRaw = RowHydrator::nullableString($row, 'customer_id');
        $voidedByRaw = RowHydrator::nullableString($row, 'voided_by_user_id');

        return new Sale(
            id: $saleId,
            tenantId: $tenantId,
            sellerUserId: Uuid::fromString(RowHydrator::string($row, 'seller_user_id')),
            customerId: $customerRaw !== null ? Uuid::fromString($customerRaw) : null,
            invoiceNumber: RowHydrator::string($row, 'invoice_number'),
            appliedRate: new ExchangeRate(RowHydrator::int($row, 'applied_rate_scaled')),
            items: $items,
            payments: $payments,
            status: SaleStatus::from(RowHydrator::string($row, 'status')),
            createdAt: RowHydrator::dateTime($row, 'created_at'),
            voidedAt: RowHydrator::nullableDateTime($row, 'voided_at'),
            voidedByUserId: $voidedByRaw !== null ? Uuid::fromString($voidedByRaw) : null,
            voidReason: RowHydrator::nullableString($row, 'void_reason'),
        );
    }
}
