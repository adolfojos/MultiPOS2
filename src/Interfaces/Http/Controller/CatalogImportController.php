<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use MultiPOS\Application\Import\Contract\SpreadsheetWriterInterface;
use MultiPOS\Application\Import\DTO\ImportCommitResultDTO;
use MultiPOS\Application\Import\DTO\ImportPreviewResultDTO;
use MultiPOS\Application\Import\UseCase\CommitMasterCatalogImportUseCase;
use MultiPOS\Application\Import\UseCase\CommitTenantCatalogImportUseCase;
use MultiPOS\Application\Import\UseCase\PreviewMasterCatalogImportUseCase;
use MultiPOS\Application\Import\UseCase\PreviewTenantCatalogImportUseCase;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class CatalogImportController
{
    public function __construct(
        private SpreadsheetWriterInterface $writer,
        private PreviewTenantCatalogImportUseCase $previewTenantUseCase,
        private CommitTenantCatalogImportUseCase $commitTenantUseCase,
        private PreviewMasterCatalogImportUseCase $previewMasterUseCase,
        private CommitMasterCatalogImportUseCase $commitMasterUseCase,
    ) {}

    public function publicTemplate(Request $request): Response
    {
        $scope = strtolower($request->routeParam('scope'));

        return match ($scope) {
            'tenant' => $this->tenantTemplate($request),
            'master' => $this->masterTemplate($request),
            default => throw new InvalidValueException('Tipo de plantilla no reconocido. Use "tenant" o "master".'),
        };
    }

    public function tenantTemplate(Request $request): Response
    {
        $headers = [
            'SKU', 'EAN/UPC', 'Nombre', 'Descripción', 'Marca', 'Categoría',
            'Unidad', 'Costo USD', 'Precio USD', 'Stock inicial', 'Stock mínimo',
        ];
        $rows = [
            [
                'EJEMPLO-QUESO-1K',
                '7591016001011',
                'Queso Blanco Llanero 1Kg (Ejemplo)',
                'Textura firme, sabor tradicional, empacado al vacío',
                'Finca Local',
                'Lácteos',
                'kg',
                '4.50',
                '6.00',
                '15',
                '4',
            ],
        ];

        return $this->buildSpreadsheetResponse(
            format: strtolower($request->queryParam('format') ?? 'xlsx'),
            baseName: 'plantilla_catalogo_comercio',
            sheetName: 'Catalogo Comercio',
            headers: $headers,
            rows: $rows,
        );
    }

    public function masterTemplate(Request $request): Response
    {
        $headers = ['EAN/UPC', 'Nombre', 'Descripción', 'Marca', 'Categoría', 'Unidad', 'Estado'];
        $rows = [
            [
                '7591016001011',
                'Harina de Maíz Precocida 1Kg (Ejemplo)',
                'Harina de maíz blanco precocida, paquete sellado de 1 kg',
                'P.A.N.',
                'Víveres',
                'kg',
                'Verificado',
            ],
        ];

        return $this->buildSpreadsheetResponse(
            format: strtolower($request->queryParam('format') ?? 'xlsx'),
            baseName: 'plantilla_catalogo_maestro',
            sheetName: 'Catalogo Maestro',
            headers: $headers,
            rows: $rows,
        );
    }

    public function previewTenant(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        [$filename, $binary] = $this->decodeUpload($request);

        $preview = $this->previewTenantUseCase->execute($tenantId, $filename, $binary);

        return JsonResponder::ok($this->serializePreview($preview));
    }

    public function commitTenant(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();
        $rows = InputValidator::requireListOfObjects($request->body, 'rows');
        $filename = InputValidator::optionalString($request->body, 'filename') ?? 'import.xlsx';

        $result = $this->commitTenantUseCase->execute($tenantId, $context->userId(), $rows, $filename);

        return JsonResponder::ok($this->serializeCommit($result));
    }

    public function previewMaster(Request $request): Response
    {
        [$filename, $binary] = $this->decodeUpload($request);

        $preview = $this->previewMasterUseCase->execute($filename, $binary);

        return JsonResponder::ok($this->serializePreview($preview));
    }

    public function commitMaster(Request $request): Response
    {
        $context = $request->requireContext();
        $rows = InputValidator::requireListOfObjects($request->body, 'rows');
        $filename = InputValidator::optionalString($request->body, 'filename') ?? 'import_master.xlsx';

        $result = $this->commitMasterUseCase->execute($context->role(), $context->userId(), $rows, $filename);

        return JsonResponder::ok($this->serializeCommit($result));
    }

    public function errorReport(Request $request): Response
    {
        $rawIssues = InputValidator::requireListOfObjects($request->body, 'issues');
        $format = strtolower(InputValidator::optionalString($request->body, 'format') ?? 'xlsx');

        $headers = ['Fila', 'Identificador (SKU / EAN)', 'Nombre', 'Estado', 'Motivo'];
        $rows = [];

        foreach ($rawIssues as $issue) {
            $rowNum = is_int($issue['row_number'] ?? null) ? (string) $issue['row_number'] : '';
            $ident = is_string($issue['identifier'] ?? null) ? $issue['identifier'] : '';
            $name = is_string($issue['name'] ?? null) ? $issue['name'] : '';
            $status = is_string($issue['status'] ?? null) ? $issue['status'] : 'ERROR';
            $reason = is_string($issue['reason'] ?? null) ? $issue['reason'] : '';
            $rows[] = [$rowNum, $ident, $name, $status, $reason];
        }

        return $this->buildSpreadsheetResponse(
            format: $format,
            baseName: 'reporte_errores_importacion',
            sheetName: 'Errores Importacion',
            headers: $headers,
            rows: $rows,
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function decodeUpload(Request $request): array
    {
        $filename = InputValidator::requireString($request->body, 'filename');
        $b64 = InputValidator::requireString($request->body, 'content_base64');
        $binary = base64_decode($b64, true);

        if (!is_string($binary)) {
            throw new InvalidValueException('El contenido codificado del archivo no es valido.');
        }

        return [$filename, $binary];
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    private function buildSpreadsheetResponse(
        string $format,
        string $baseName,
        string $sheetName,
        array $headers,
        array $rows,
    ): Response {
        if ($format === 'csv') {
            $body = $this->writer->writeCsv($headers, $rows);

            return Response::raw(
                body: $body,
                contentType: 'text/csv; charset=UTF-8',
                statusCode: 200,
                extraHeaders: [
                    'Content-Disposition' => sprintf('attachment; filename="%s.csv"', $baseName),
                    'Content-Length' => (string) strlen($body),
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        if ($format !== 'xlsx') {
            throw new InvalidValueException(sprintf('Formato de hoja de calculo no soportado: "%s". Use xlsx o csv.', $format));
        }

        $body = $this->writer->writeXlsx($sheetName, $headers, $rows);

        return Response::raw(
            body: $body,
            contentType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            statusCode: 200,
            extraHeaders: [
                'Content-Disposition' => sprintf('attachment; filename="%s.xlsx"', $baseName),
                'Content-Length' => (string) strlen($body),
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePreview(ImportPreviewResultDTO $p): array
    {
        return [
            'catalog_type' => $p->catalogType,
            'filename' => $p->filename,
            'total_rows' => $p->totalRows,
            'valid_count' => $p->validCount,
            'duplicate_count' => $p->duplicateCount,
            'error_count' => $p->errorCount,
            'rows' => array_map(
                static fn($r): array => [
                    'row_number' => $r->rowNumber,
                    'status' => $r->status,
                    'identifier' => $r->identifier,
                    'name' => $r->name,
                    'errors' => $r->errors,
                    'normalized' => $r->normalized,
                    'existing' => $r->existing,
                    'default_action' => $r->defaultAction,
                ],
                $p->rows,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCommit(ImportCommitResultDTO $c): array
    {
        return [
            'created_count' => $c->createdCount,
            'updated_count' => $c->updatedCount,
            'stock_added_count' => $c->stockAddedCount,
            'skipped_count' => $c->skippedCount,
            'error_count' => $c->errorCount,
            'issues' => array_map(
                static fn($i): array => [
                    'row_number' => $i->rowNumber,
                    'identifier' => $i->identifier,
                    'name' => $i->name,
                    'status' => $i->status,
                    'reason' => $i->reason,
                ],
                $c->issues,
            ),
        ];
    }
}
