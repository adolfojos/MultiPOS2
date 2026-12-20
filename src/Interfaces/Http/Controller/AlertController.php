<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use MultiPOS\Application\Alerts\DTO\AlertSummaryDTO;
use MultiPOS\Application\Alerts\UseCase\GetPlatformAlertsUseCase;
use MultiPOS\Application\Alerts\UseCase\GetTenantAlertsUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Import\Contract\SpreadsheetWriterInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class AlertController
{
    public function __construct(
        private GetTenantAlertsUseCase $getTenantAlerts,
        private GetPlatformAlertsUseCase $getPlatformAlerts,
        private GetEffectiveExchangeRateUseCase $getEffectiveRate,
        private SpreadsheetWriterInterface $spreadsheetWriter,
    ) {}

    public function tenantAlerts(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();

        $summary = $this->getTenantAlerts->execute(
            tenantId: $tenantId,
            actorRole: $context->role(),
            severityFilter: $request->queryParam('severity'),
            categoryFilter: $request->queryParam('category'),
        );

        return JsonResponder::ok($this->serializeSummary($summary));
    }

    public function platformAlerts(Request $request): Response
    {
        $summary = $this->getPlatformAlerts->execute(
            severityFilter: $request->queryParam('severity'),
            categoryFilter: $request->queryParam('category'),
        );

        return JsonResponder::ok($this->serializeSummary($summary));
    }

    public function restockList(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();
        $format = strtolower($request->queryParam('format') ?? 'xlsx');

        $summary = $this->getTenantAlerts->execute(
            tenantId: $tenantId,
            actorRole: $context->role(),
            severityFilter: null,
            categoryFilter: 'INVENTORY',
        );
        $rate = $this->getEffectiveRate->execute($tenantId)->rate;

        $headers = [
            'Prioridad',
            'SKU',
            'Producto',
            'Unidad',
            'Stock actual',
            'Stock mínimo',
            'Cantidad sugerida',
            'Costo unitario USD',
            'Inversión estimada USD',
            'Inversión estimada Bs.',
        ];
        $rows = [];

        foreach ($summary->items as $item) {
            $p = $item->actionPayload;
            $sku = is_string($p['local_sku'] ?? null) ? $p['local_sku'] : '';
            $name = is_string($p['name'] ?? null) ? $p['name'] : $item->title;
            $unit = is_string($p['unit_label'] ?? null) ? $p['unit_label'] : 'und';
            $stock = is_int($p['stock_quantity'] ?? null) ? $p['stock_quantity'] : 0;
            $minStock = is_int($p['min_stock_quantity'] ?? null) ? $p['min_stock_quantity'] : 0;
            $suggested = is_int($p['suggested_restock_qty'] ?? null) ? $p['suggested_restock_qty'] : 1;
            $costStr = is_string($p['cost_usd'] ?? null) ? $p['cost_usd'] : '0.00';

            $unitCost = Money::fromDecimalString($costStr, Currency::USD);
            $estUsd = Money::usd($unitCost->amountCents * $suggested);
            $estVes = $rate->convertUsdToVes($estUsd);

            $rows[] = [
                $item->severity === 'CRITICAL' ? 'CRÍTICA (Agotado)' : 'ADVERTENCIA (Bajo)',
                $sku,
                $name,
                $unit,
                (string) $stock,
                (string) $minStock,
                (string) $suggested,
                $unitCost->toDecimalString(),
                $estUsd->toDecimalString(),
                $estVes->toDecimalString(),
            ];
        }

        if ($format === 'csv') {
            $body = $this->spreadsheetWriter->writeCsv($headers, $rows);

            return Response::raw(
                body: $body,
                contentType: 'text/csv; charset=UTF-8',
                statusCode: 200,
                extraHeaders: [
                    'Content-Disposition' => 'attachment; filename="lista_reposicion_inventario.csv"',
                    'Content-Length' => (string) strlen($body),
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        if ($format !== 'xlsx') {
            throw new InvalidValueException(sprintf('Formato no soportado: "%s". Use xlsx o csv.', $format));
        }

        $body = $this->spreadsheetWriter->writeXlsx('Lista Reposicion', $headers, $rows);

        return Response::raw(
            body: $body,
            contentType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            statusCode: 200,
            extraHeaders: [
                'Content-Disposition' => 'attachment; filename="lista_reposicion_inventario.xlsx"',
                'Content-Length' => (string) strlen($body),
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSummary(AlertSummaryDTO $s): array
    {
        return [
            'scope' => $s->scope,
            'total' => $s->total,
            'critical' => $s->critical,
            'warning' => $s->warning,
            'by_category' => $s->byCategory,
            'generated_at' => $s->generatedAt,
            'items' => array_map(
                static fn($item): array => [
                    'id' => $item->id,
                    'severity' => $item->severity,
                    'category' => $item->category,
                    'code' => $item->code,
                    'title' => $item->title,
                    'subtitle' => $item->subtitle,
                    'badge_label' => $item->badgeLabel,
                    'occurred_at' => $item->occurredAt,
                    'entity_id' => $item->entityId,
                    'action_type' => $item->actionType,
                    'can_act' => $item->canAct,
                    'action_payload' => $item->actionPayload,
                ],
                $s->items,
            ),
        ];
    }
}
