<?php

declare(strict_types=1);

namespace MultiPOS\Application\Analytics\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Inventory\UseCase\ListTenantInventoryUseCase;
use MultiPOS\Domain\Analytics\Contract\AnalyticsRepositoryInterface;
use MultiPOS\Domain\Analytics\Contract\ReportExporterInterface;
use MultiPOS\Domain\Analytics\ValueObject\ExportedReport;
use MultiPOS\Domain\Analytics\ValueObject\ExportReportType;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class ExportAdminReportUseCase
{
    public function __construct(
        private SaleRepositoryInterface $saleRepository,
        private AnalyticsRepositoryInterface $analyticsRepository,
        private ListTenantInventoryUseCase $listInventoryUseCase,
        private CreditAccountRepositoryInterface $creditRepository,
        private CustomerRepositoryInterface $customerRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private ReportExporterInterface $exporter,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, ExportReportType $type, ?DateRange $range = null): ExportedReport
    {
        $now = $this->clock->now();
        $effectiveRange = $range ?? new DateRange(
            $now->modify('-30 days')->setTime(0, 0, 0),
            $now->setTime(23, 59, 59),
        );
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        return match ($type) {
            ExportReportType::SALES => $this->exportSales($tenantId, $effectiveRange),
            ExportReportType::CASH_FLOW => $this->exportCashFlow($tenantId, $effectiveRange, $rate),
            ExportReportType::INVENTORY_VALUATION => $this->exportInventoryValuation($tenantId),
            ExportReportType::RECEIVABLES => $this->exportReceivables($tenantId, $rate),
        };
    }

    private function exportSales(TenantId $tenantId, DateRange $range): ExportedReport
    {
        $sales = $this->saleRepository->findByTenant($tenantId, $range, 1000, 0);
        $rows = [];

        foreach ($sales as $sale) {
            $rows[] = [
                $sale->createdAt()->format('Y-m-d H:i:s'),
                $sale->invoiceNumber(),
                $sale->status()->value,
                $sale->appliedRate()->toDecimalString(),
                $sale->totalUsd()->toDecimalString(),
                $sale->totalVes()->toDecimalString(),
                $sale->totalCostUsd()->toDecimalString(),
                $sale->grossProfitUsd()->toDecimalString(),
                $sale->creditUsd()->toDecimalString(),
            ];
        }

        return $this->exporter->exportCsv(
            'ventas_' . $this->clock->now()->format('Ymd'),
            ['Fecha', 'Comprobante', 'Estado', 'Tasa VES/USD', 'Total USD', 'Total VES', 'Costo USD', 'Utilidad Bruta USD', 'Credito USD'],
            $rows,
        );
    }

    private function exportCashFlow(TenantId $tenantId, DateRange $range, ExchangeRate $rate): ExportedReport
    {
        $summary = $this->analyticsRepository->getCashFlowSummary($tenantId, $range, $rate);
        $rows = [];

        foreach ($summary->byPaymentMethod as $item) {
            $rows[] = [
                $item->method->label(),
                $item->totalNativeAmount->currency->value,
                $item->totalNativeAmount->toDecimalString(),
                $item->totalEquivalentUsd->toDecimalString(),
                (string) $item->transactionsCount,
            ];
        }

        $rows[] = [
            'TOTAL INGRESOS',
            'USD/VES',
            'Bs. ' . $summary->totalInflow->ves->toDecimalString(),
            $summary->totalInflow->usd->toDecimalString(),
            '',
        ];
        $rows[] = [
            'SALDO PENDIENTE POR COBRAR',
            'USD/VES',
            'Bs. ' . $summary->totalCreditPending->ves->toDecimalString(),
            $summary->totalCreditPending->usd->toDecimalString(),
            '',
        ];

        return $this->exporter->exportCsv(
            'flujo_caja_' . $this->clock->now()->format('Ymd'),
            ['Metodo de Pago', 'Moneda', 'Total Nativo', 'Equivalente USD', 'Transacciones'],
            $rows,
        );
    }

    private function exportInventoryValuation(TenantId $tenantId): ExportedReport
    {
        $products = $this->listInventoryUseCase->execute($tenantId, true, false, null, 2000, 0);
        $rows = [];

        foreach ($products as $p) {
            $investedUsd = $p->cost->usd->multiplyByInt($p->stockQuantity);
            $investedVes = $p->cost->ves->multiplyByInt($p->stockQuantity);
            $retailUsd = $p->salePrice->usd->multiplyByInt($p->stockQuantity);
            $retailVes = $p->salePrice->ves->multiplyByInt($p->stockQuantity);
            $profitUsd = $retailUsd->subtract($investedUsd);

            $rows[] = [
                $p->localSku->value,
                $p->name,
                $p->isCustomProduct ? 'EXCLUSIVO' : 'MAESTRO',
                (string) $p->stockQuantity,
                (string) $p->minStockQuantity,
                $p->cost->usd->toDecimalString(),
                $p->salePrice->usd->toDecimalString(),
                $p->salePrice->ves->toDecimalString(),
                $investedUsd->toDecimalString(),
                $investedVes->toDecimalString(),
                $retailUsd->toDecimalString(),
                $retailVes->toDecimalString(),
                $profitUsd->toDecimalString(),
            ];
        }

        return $this->exporter->exportCsv(
            'valoracion_inventario_' . $this->clock->now()->format('Ymd'),
            [
                'SKU',
                'Producto',
                'Origen',
                'Stock',
                'Stock Min',
                'Costo Unit USD',
                'Precio Unit USD',
                'Precio Unit VES',
                'Capital Invertido USD',
                'Capital Invertido VES',
                'Valor Venta USD',
                'Valor Venta VES',
                'Utilidad Proyectada USD',
            ],
            $rows,
        );
    }

    private function exportReceivables(TenantId $tenantId, ExchangeRate $rate): ExportedReport
    {
        $accounts = $this->creditRepository->findByTenant($tenantId, null, null, 1000, 0);
        $now = $this->clock->now();
        $rows = [];

        foreach ($accounts as $account) {
            $customer = $this->customerRepository->findById($tenantId, $account->customerId());
            $balance = $account->balanceAtRate($rate);

            $rows[] = [
                $customer !== null ? $customer->fullName() : $account->customerId()->value,
                $customer !== null ? $customer->documentId() : '',
                $customer !== null && $customer->whatsappPhone() !== null ? $customer->whatsappPhone()->e164 : '',
                $account->originalAmountUsd()->toDecimalString(),
                $balance->usd->toDecimalString(),
                $balance->ves->toDecimalString(),
                $account->dueDate()->format('Y-m-d'),
                $account->effectiveStatusAt($now)->value,
            ];
        }

        return $this->exporter->exportCsv(
            'cuentas_por_cobrar_' . $now->format('Ymd'),
            ['Cliente', 'Documento', 'WhatsApp', 'Monto Original USD', 'Saldo USD', 'Saldo VES', 'Vencimiento', 'Estado'],
            $rows,
        );
    }
}
