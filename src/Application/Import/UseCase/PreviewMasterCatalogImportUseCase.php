<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\UseCase;

use MultiPOS\Application\Import\Contract\SpreadsheetReaderInterface;
use MultiPOS\Application\Import\DTO\ImportPreviewResultDTO;
use MultiPOS\Application\Import\DTO\ImportRowPreviewDTO;
use MultiPOS\Application\Import\ImportValueParser;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;

final readonly class PreviewMasterCatalogImportUseCase
{
    public function __construct(
        private SpreadsheetReaderInterface $reader,
        private MasterProductRepositoryInterface $masterProductRepository,
    ) {}

    public function execute(string $filename, string $binaryContent): ImportPreviewResultDTO
    {
        $rawRows = $this->reader->read($filename, $binaryContent);

        if (count($rawRows) < 2) {
            throw new InvalidValueException('El archivo debe incluir una fila de encabezados y al menos una fila de datos.');
        }

        $headerMap = $this->mapHeaders($rawRows[0]);

        $seenBarcodes = [];
        $previewRows = [];
        $validCount = 0;
        $duplicateCount = 0;
        $errorCount = 0;

        for ($i = 1, $total = count($rawRows); $i < $total; ++$i) {
            $rowNumber = $i + 1;
            $cols = $rawRows[$i];

            $eanRaw = $this->cell($cols, $headerMap, 'ean');
            $nameRaw = $this->cell($cols, $headerMap, 'name');
            $descRaw = $this->cell($cols, $headerMap, 'description');
            $brandRaw = $this->cell($cols, $headerMap, 'brand');
            $catRaw = $this->cell($cols, $headerMap, 'category');
            $unitRaw = $this->cell($cols, $headerMap, 'unit');
            $statusRaw = $this->cell($cols, $headerMap, 'status');

            $errors = [];
            $internalWithoutEan = ImportValueParser::isExplicitInternalEanMarker($eanRaw);
            $barcode = null;

            if (!$internalWithoutEan) {
                try {
                    $barcode = Barcode::fromString($eanRaw);
                } catch (InvalidValueException $e) {
                    $errors[] = $e->getMessage();
                }
            }

            if ($nameRaw === '') {
                $errors[] = 'El campo Nombre es obligatorio.';
            }

            if ($brandRaw === '') {
                $errors[] = 'El campo Marca es obligatorio en el Catálogo Maestro.';
            }

            if ($catRaw === '') {
                $errors[] = 'El campo Categoría es obligatorio en el Catálogo Maestro.';
            }

            $unit = ImportValueParser::parseUnit($unitRaw);

            if ($unit === null) {
                $errors[] = sprintf('Unidad de medida no reconocida: "%s".', $unitRaw);
            }

            $verificationStatus = ImportValueParser::parseVerificationStatus($statusRaw);

            if ($verificationStatus === null) {
                $errors[] = sprintf('Estado invalido: "%s" (use Verificado o Pendiente).', $statusRaw);
            }

            if (mb_strlen($descRaw) > 180) {
                $errors[] = 'La descripcion no puede superar los 180 caracteres.';
            }

            if ($barcode !== null && isset($seenBarcodes[$barcode->value])) {
                $errors[] = sprintf('EAN "%s" duplicado dentro del mismo archivo (fila %d).', $barcode->value, $seenBarcodes[$barcode->value]);
            }

            $identifier = $barcode !== null ? $barcode->value : ($internalWithoutEan ? 'Sin EAN / Interno' : $eanRaw);

            if ($errors !== []) {
                ++$errorCount;
                $previewRows[] = new ImportRowPreviewDTO(
                    rowNumber: $rowNumber,
                    status: 'ERROR',
                    identifier: $identifier,
                    name: $nameRaw,
                    errors: $errors,
                    normalized: [
                        'barcode' => $eanRaw !== '' ? $eanRaw : null,
                        'name' => $nameRaw,
                    ],
                    existing: null,
                    defaultAction: 'error',
                );

                continue;
            }

            if ($barcode !== null) {
                $seenBarcodes[$barcode->value] = $rowNumber;
            }

            $existing = $barcode !== null ? $this->masterProductRepository->findByBarcode($barcode) : null;

            $normalized = [
                'barcode' => $barcode?->value,
                'internal_without_ean' => $internalWithoutEan,
                'name' => $nameRaw,
                'description' => $descRaw !== '' ? $descRaw : null,
                'brand' => $brandRaw,
                'base_category' => $catRaw,
                'unit_of_measure' => $unit->value,
                'unit_label' => $unit->shortLabel(),
                'verification_status' => $verificationStatus->value,
            ];

            if ($existing !== null) {
                ++$duplicateCount;
                $previewRows[] = new ImportRowPreviewDTO(
                    rowNumber: $rowNumber,
                    status: 'DUPLICATE',
                    identifier: $existing->barcode()->value,
                    name: $nameRaw,
                    errors: [],
                    normalized: $normalized,
                    existing: [
                        'id' => $existing->id()->value,
                        'barcode' => $existing->barcode()->value,
                        'name' => $existing->name(),
                        'brand' => $existing->brand(),
                        'verification_status' => $existing->verificationStatus()->value,
                    ],
                    defaultAction: 'skip',
                );

                continue;
            }

            ++$validCount;
            $previewRows[] = new ImportRowPreviewDTO(
                rowNumber: $rowNumber,
                status: 'VALID',
                identifier: $identifier,
                name: $nameRaw,
                errors: [],
                normalized: $normalized,
                existing: null,
                defaultAction: 'create',
            );
        }

        return new ImportPreviewResultDTO(
            catalogType: 'master',
            filename: $filename,
            totalRows: count($previewRows),
            validCount: $validCount,
            duplicateCount: $duplicateCount,
            errorCount: $errorCount,
            rows: $previewRows,
        );
    }

    /**
     * @param list<string> $headerRow
     * @return array<string, int>
     */
    private function mapHeaders(array $headerRow): array
    {
        $aliases = [
            'ean' => ['ean_upc', 'ean', 'upc', 'codigo_de_barras', 'barcode', 'codigo_barras'],
            'name' => ['nombre', 'producto', 'name', 'nombre_global'],
            'description' => ['descripcion', 'descripcion_corta', 'description', 'detalle'],
            'brand' => ['marca', 'brand'],
            'category' => ['categoria', 'categoria_base', 'category', 'base_category'],
            'unit' => ['unidad', 'unidad_de_medida', 'unit', 'und'],
            'status' => ['estado', 'status', 'verification_status'],
        ];

        $map = [];

        foreach ($headerRow as $idx => $colName) {
            $norm = ImportValueParser::normalizeHeader($colName);

            foreach ($aliases as $canonical => $variants) {
                if (!isset($map[$canonical]) && in_array($norm, $variants, true)) {
                    $map[$canonical] = $idx;
                }
            }
        }

        if (!isset($map['name']) || !isset($map['brand']) || !isset($map['category'])) {
            throw new InvalidValueException(
                'El archivo no contiene las columnas obligatorias del Catálogo Maestro (Nombre, Marca, Categoría). Descarga la plantilla oficial.',
            );
        }

        return $map;
    }

    /**
     * @param list<string> $row
     * @param array<string, int> $headerMap
     */
    private function cell(array $row, array $headerMap, string $key): string
    {
        if (!isset($headerMap[$key])) {
            return '';
        }

        return trim($row[$headerMap[$key]] ?? '');
    }
}
