<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeImmutable;
use DateTimeInterface;
use MultiPOS\Domain\Analytics\Contract\AnalyticsRepositoryInterface;
use MultiPOS\Domain\Analytics\ValueObject\CashFlowSummary;
use MultiPOS\Domain\Analytics\ValueObject\DailyMetrics;
use MultiPOS\Domain\Analytics\ValueObject\InventoryValuation;
use MultiPOS\Domain\Analytics\ValueObject\PaymentMethodBreakdown;
use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Sales\ValueObject\SaleStatus;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoAnalyticsRepository implements AnalyticsRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function getDailyMetrics(TenantId $tenantId, DateTimeImmutable $date, ExchangeRate $currentRate): DailyMetrics
    {
        $dayPrefix = $date->format('Y-m-d');

        $salesStmt = RowHydrator::prepare($this->pdo, <<<'SQL'
            SELECT
                SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END) AS completed_cnt,
                SUM(CASE WHEN status = 'VOIDED' THEN 1 ELSE 0 END) AS voided_cnt,
                COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN total_usd_cents ELSE 0 END), 0) AS gross_usd,
                COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN total_cost_usd_cents ELSE 0 END), 0) AS cost_usd,
                COALESCE(SUM(CASE WHEN status = 'COMPLETED' THEN credit_usd_cents ELSE 0 END), 0) AS credit_issued_usd
            FROM sales
            WHERE tenant_id = :tenant_id AND SUBSTR(created_at, 1, 10) = :day_prefix
        SQL);
        $salesStmt->execute([
            'tenant_id' => $tenantId->value(),
            'day_prefix' => $dayPrefix,
        ]);
        $salesRow = $salesStmt->fetch(PDO::FETCH_ASSOC);

        $completedCount = is_array($salesRow) && $salesRow['completed_cnt'] !== null ? RowHydrator::int($salesRow, 'completed_cnt') : 0;
        $voidedCount = is_array($salesRow) && $salesRow['voided_cnt'] !== null ? RowHydrator::int($salesRow, 'voided_cnt') : 0;
        $grossUsd = Money::usd(is_array($salesRow) ? RowHydrator::int($salesRow, 'gross_usd') : 0);
        $costUsd = Money::usd(is_array($salesRow) ? RowHydrator::int($salesRow, 'cost_usd') : 0);
        $creditIssuedUsd = Money::usd(is_array($salesRow) ? RowHydrator::int($salesRow, 'credit_issued_usd') : 0);

        $collectedStmt = RowHydrator::prepare($this->pdo, <<<'SQL'
            SELECT COALESCE(SUM(applied_usd_cents), 0) AS collected_usd
            FROM credit_payments
            WHERE tenant_id = :tenant_id AND SUBSTR(paid_at, 1, 10) = :day_prefix
        SQL);
        $collectedStmt->execute([
            'tenant_id' => $tenantId->value(),
            'day_prefix' => $dayPrefix,
        ]);
        $collectedRow = $collectedStmt->fetch(PDO::FETCH_ASSOC);
        $creditCollectedUsd = Money::usd(is_array($collectedRow) ? RowHydrator::int($collectedRow, 'collected_usd') : 0);

        return new DailyMetrics(
            date: $date,
            completedSalesCount: $completedCount,
            voidedSalesCount: $voidedCount,
            grossSales: BimonetaryAmount::fromUsd($grossUsd, $currentRate),
            costOfGoodsSold: BimonetaryAmount::fromUsd($costUsd, $currentRate),
            netProfit: BimonetaryAmount::fromUsd($grossUsd->subtract($costUsd), $currentRate),
            creditIssued: BimonetaryAmount::fromUsd($creditIssuedUsd, $currentRate),
            creditCollected: BimonetaryAmount::fromUsd($creditCollectedUsd, $currentRate),
        );
    }

    public function getDailySeries(TenantId $tenantId, DateRange $range, ExchangeRate $currentRate): array
    {
        $series = [];
        $cursor = $range->from->setTime(0, 0, 0);
        $end = $range->to->setTime(0, 0, 0);

        while ($cursor <= $end) {
            $series[] = $this->getDailyMetrics($tenantId, $cursor, $currentRate);
            $cursor = $cursor->modify('+1 day');
        }

        return $series;
    }

    public function getCashFlowSummary(TenantId $tenantId, DateRange $range, ExchangeRate $currentRate): CashFlowSummary
    {
        $fromIso = $range->from->format(DateTimeInterface::ATOM);
        $toIso = $range->to->format(DateTimeInterface::ATOM);

        $sql = <<<'SQL'
            SELECT p.method, p.currency, SUM(p.amount_cents) AS total_native, SUM(p.equivalent_usd_cents) AS total_usd, COUNT(*) AS tx_cnt
            FROM payments p
            INNER JOIN sales s ON s.id = p.sale_id AND s.tenant_id = p.tenant_id
            WHERE p.tenant_id = :tenant_id
              AND s.status = :status
              AND p.method != :credit_method
              AND s.created_at >= :from_iso
              AND s.created_at <= :to_iso
            GROUP BY p.method, p.currency
        SQL;

        $stmt = RowHydrator::prepare($this->pdo, $sql);
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'status' => SaleStatus::COMPLETED->value,
            'credit_method' => PaymentMethod::CREDIT->value,
            'from_iso' => $fromIso,
            'to_iso' => $toIso,
        ]);

        /** @var array<string, array{method: PaymentMethod, currency: Currency, native: int, usd: int, count: int}> $aggregates */
        $aggregates = [];
        $cashSalesUsdCents = 0;
        $cashSalesCount = 0;

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $method = PaymentMethod::from(RowHydrator::string($row, 'method'));
            $currency = Currency::from(RowHydrator::string($row, 'currency'));
            $usd = RowHydrator::int($row, 'total_usd');
            $cnt = RowHydrator::int($row, 'tx_cnt');
            $cashSalesUsdCents += $usd;
            $cashSalesCount += $cnt;
            $key = $method->value . '|' . $currency->value;
            $aggregates[$key] = [
                'method' => $method,
                'currency' => $currency,
                'native' => RowHydrator::int($row, 'total_native'),
                'usd' => $usd,
                'count' => $cnt,
            ];
        }

        $creditPaySql = <<<'SQL'
            SELECT method, currency, SUM(amount_cents) AS total_native, SUM(applied_usd_cents) AS total_usd, COUNT(*) AS tx_cnt
            FROM credit_payments
            WHERE tenant_id = :tenant_id
              AND paid_at >= :from_iso
              AND paid_at <= :to_iso
            GROUP BY method, currency
        SQL;

        $cpStmt = RowHydrator::prepare($this->pdo, $creditPaySql);
        $cpStmt->execute([
            'tenant_id' => $tenantId->value(),
            'from_iso' => $fromIso,
            'to_iso' => $toIso,
        ]);

        $creditCollectionsUsdCents = 0;
        $creditCollectionsCount = 0;

        while (is_array($row = $cpStmt->fetch(PDO::FETCH_ASSOC))) {
            $method = PaymentMethod::from(RowHydrator::string($row, 'method'));
            $currency = Currency::from(RowHydrator::string($row, 'currency'));
            $usd = RowHydrator::int($row, 'total_usd');
            $cnt = RowHydrator::int($row, 'tx_cnt');
            $creditCollectionsUsdCents += $usd;
            $creditCollectionsCount += $cnt;
            $key = $method->value . '|' . $currency->value;

            if (!isset($aggregates[$key])) {
                $aggregates[$key] = [
                    'method' => $method,
                    'currency' => $currency,
                    'native' => 0,
                    'usd' => 0,
                    'count' => 0,
                ];
            }

            $aggregates[$key]['native'] += RowHydrator::int($row, 'total_native');
            $aggregates[$key]['usd'] += $usd;
            $aggregates[$key]['count'] += $cnt;
        }

        $breakdowns = [];
        $totalInflowUsdCents = 0;

        foreach ($aggregates as $agg) {
            $totalInflowUsdCents += $agg['usd'];
            $breakdowns[] = new PaymentMethodBreakdown(
                method: $agg['method'],
                totalNativeAmount: new Money($agg['native'], $agg['currency']),
                totalEquivalentUsd: Money::usd($agg['usd']),
                transactionsCount: $agg['count'],
            );
        }

        $pendingStmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT COALESCE(SUM(balance_usd_cents), 0) AS pending_usd FROM credit_accounts WHERE tenant_id = :tenant_id',
        );
        $pendingStmt->execute(['tenant_id' => $tenantId->value()]);
        $pendingRow = $pendingStmt->fetch(PDO::FETCH_ASSOC);
        $pendingUsd = Money::usd(is_array($pendingRow) ? RowHydrator::int($pendingRow, 'pending_usd') : 0);

        return new CashFlowSummary(
            range: $range,
            totalInflow: BimonetaryAmount::fromUsd(Money::usd($totalInflowUsdCents), $currentRate),
            totalCreditPending: BimonetaryAmount::fromUsd($pendingUsd, $currentRate),
            byPaymentMethod: $breakdowns,
            cashSalesInflow: BimonetaryAmount::fromUsd(Money::usd($cashSalesUsdCents), $currentRate),
            cashSalesCount: $cashSalesCount,
            creditCollectionsInflow: BimonetaryAmount::fromUsd(Money::usd($creditCollectionsUsdCents), $currentRate),
            creditCollectionsCount: $creditCollectionsCount,
        );
    }

    public function getInventoryValuation(TenantId $tenantId, ExchangeRate $currentRate): InventoryValuation
    {
        $sql = <<<'SQL'
            SELECT
                COUNT(*) AS active_products,
                COALESCE(SUM(stock_quantity), 0) AS total_units,
                SUM(CASE WHEN stock_quantity <= min_stock_quantity THEN 1 ELSE 0 END) AS low_stock_cnt,
                COALESCE(SUM(cost_usd_cents * stock_quantity), 0) AS total_cost_usd,
                COALESCE(SUM(sale_price_usd_cents * stock_quantity), 0) AS total_retail_usd
            FROM tenant_products
            WHERE tenant_id = :tenant_id AND is_active = 1
        SQL;

        $stmt = RowHydrator::prepare($this->pdo, $sql);
        $stmt->execute(['tenant_id' => $tenantId->value()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $activeCount = is_array($row) ? RowHydrator::int($row, 'active_products') : 0;
        $totalUnits = is_array($row) ? RowHydrator::int($row, 'total_units') : 0;
        $lowStockCount = is_array($row) && $row['low_stock_cnt'] !== null ? RowHydrator::int($row, 'low_stock_cnt') : 0;
        $costUsd = Money::usd(is_array($row) ? RowHydrator::int($row, 'total_cost_usd') : 0);
        $retailUsd = Money::usd(is_array($row) ? RowHydrator::int($row, 'total_retail_usd') : 0);

        return new InventoryValuation(
            activeProductsCount: $activeCount,
            totalUnitsInStock: $totalUnits,
            lowStockProductsCount: $lowStockCount,
            investedCapitalCost: BimonetaryAmount::fromUsd($costUsd, $currentRate),
            projectedRetailValue: BimonetaryAmount::fromUsd($retailUsd, $currentRate),
            projectedNetProfit: BimonetaryAmount::fromUsd($retailUsd->subtract($costUsd), $currentRate),
        );
    }
}
