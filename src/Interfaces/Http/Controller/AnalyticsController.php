<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use DateTimeImmutable;
use DateTimeInterface;
use MultiPOS\Application\Analytics\UseCase\ExportAdminReportUseCase;
use MultiPOS\Application\Analytics\UseCase\GetCashFlowReportUseCase;
use MultiPOS\Application\Analytics\UseCase\GetDashboardMetricsUseCase;
use MultiPOS\Application\Analytics\UseCase\GetInventoryValuationUseCase;
use MultiPOS\Application\Analytics\UseCase\ListAuditLogsUseCase;
use MultiPOS\Domain\Analytics\ValueObject\ExportReportType;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class AnalyticsController
{
    public function __construct(
        private GetDashboardMetricsUseCase $dashboardUseCase,
        private GetCashFlowReportUseCase $cashFlowUseCase,
        private GetInventoryValuationUseCase $inventoryValuationUseCase,
        private ListAuditLogsUseCase $auditLogsUseCase,
        private ExportAdminReportUseCase $exportReportUseCase,
        private ClockInterface $clock,
    ) {}

    public function dashboard(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $days = (int) ($request->queryParam('days') ?? '7');
        $snapshot = $this->dashboardUseCase->execute($tenantId, max(1, min(90, $days)));

        return JsonResponder::ok([
            'effective_rate' => [
                'rate' => $snapshot->effectiveRate->rate->toDecimalString(),
                'source' => $snapshot->effectiveRate->source->value,
                'effective_at' => $snapshot->effectiveRate->effectiveAt->format(DateTimeInterface::ATOM),
            ],
            'today' => JsonResponder::dailyMetrics($snapshot->today),
            'daily_series' => array_map(
                static fn($m): array => JsonResponder::dailyMetrics($m),
                $snapshot->recentDailySeries,
            ),
            'inventory_valuation' => JsonResponder::inventoryValuation($snapshot->inventoryValuation),
        ]);
    }

    public function cashFlow(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $now = $this->clock->now();
        $daysRaw = $request->queryParam('days');
        $fromParam = $request->queryParam('from');
        $toParam = $request->queryParam('to');

        if ($fromParam !== null && trim($fromParam) !== '') {
            $from = new DateTimeImmutable($fromParam);
            $to = $toParam !== null && trim($toParam) !== ''
                ? new DateTimeImmutable($toParam)
                : $now->setTime(23, 59, 59);
        } elseif ($daysRaw !== null && is_numeric($daysRaw)) {
            $days = max(1, min(365, (int) $daysRaw));
            $from = $days === 1
                ? $now->setTime(0, 0, 0)
                : $now->modify(sprintf('-%d days', $days - 1))->setTime(0, 0, 0);
            $to = $now->setTime(23, 59, 59);
        } else {
            $from = $now->modify('-30 days')->setTime(0, 0, 0);
            $to = $now->setTime(23, 59, 59);
        }

        $summary = $this->cashFlowUseCase->execute(
            $tenantId,
            new DateRange($from, $to),
        );

        return JsonResponder::ok(JsonResponder::cashFlow($summary));
    }

    public function inventoryValuation(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $valuation = $this->inventoryValuationUseCase->execute($tenantId);

        return JsonResponder::ok(JsonResponder::inventoryValuation($valuation));
    }

    public function auditLogs(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $logs = $this->auditLogsUseCase->execute($tenantId);

        return JsonResponder::ok(array_map(
            static fn($l): array => JsonResponder::auditLog($l),
            $logs,
        ));
    }

    public function exportReport(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $typeRaw = strtolower($request->routeParam('type'));
        $type = ExportReportType::tryFrom($typeRaw);

        if ($type === null) {
            throw new InvalidValueException(
                sprintf('Tipo de reporte invalido: "%s". Valores permitidos: sales, cash-flow, inventory-valuation, receivables.', $typeRaw),
            );
        }

        $from = $request->queryParam('from');
        $to = $request->queryParam('to');
        $range = ($from !== null && $to !== null)
            ? new DateRange(new DateTimeImmutable($from), new DateTimeImmutable($to))
            : null;

        $report = $this->exportReportUseCase->execute($tenantId, $type, $range);

        return Response::raw(
            body: $report->content,
            contentType: $report->contentType,
            statusCode: 200,
            extraHeaders: ['Content-Disposition' => sprintf('attachment; filename="%s"', $report->filename)],
        );
    }
}
