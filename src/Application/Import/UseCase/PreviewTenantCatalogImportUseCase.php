<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Import\Contract\SpreadsheetReaderInterface;
use MultiPOS\Application\Import\DTO\ImportPreviewResultDTO;
use MultiPOS\Application\Import\DTO\ImportRowPreviewDTO;
use MultiPOS\Application\Import\ImportValueParser;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class PreviewTenantCatalogImportUseCase
{
    public function __construct(
        private SpreadsheetReaderInterface $reader,
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
    ) {}

    public function execute(TenantId $tenantId, string $filename, string $binaryContent): ImportPreviewResultDTO
    {
        $rawRows = $this->reader->read($filename, $binaryContent);

        if (count($rawRows) < 2) {
            throw new InvalidValueException('El archivo debe incluir una fila de encabezados y al menos una fila de datos.');
        }

        $headerMap = $this->mapHeaders($rawRows[0]);
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        $seenSkus = [];
        $seenBarcodes = [];
        $previewRows = [];
        $validCount = 0;
        $duplicateCount = 0;
        $errorCount = 0;

        for ($i = 1, $total = count($rawRows); $i < $total; ++$i) {
            $rowNumber = $i + 1;
            $cols = $rawRows[$i];

            $skuRaw = $this->cell($cols, $headerMap, 'sku');
            $eanRaw = $this->cell($cols, $headerMap, 'ean');
            $nameRaw = $this->cell($cols, $headerMap, 'name');
            $descRaw = $this->cell($cols, $headerMap, 'description');
            $brandRaw = $this->cell($cols, $headerMap, 'brand');
            $catRaw = $this->cell($cols, $headerMap, 'category');
            $unitRaw = $this->cell($cols, $headerMap, 'unit');
            $costRaw = $this->cell($cols, $headerMap, 'cost_usd');
            $priceRaw = $this->cell($cols, $headerMap, 'price_usd');
            $stockRaw = $this->cell($cols, $headerMap, 'stock_initial');
            $minStockRaw = $this->cell($cols, $headerMap, 'stock_min');
            $locationRaw = $this->cell($cols, $headerMap, 'location');

            $errors = [];
            $sku = null;

            if ($skuRaw === '') {
                $errors[] = 'El campo SKU es obligatorio.';
            } else {
                try {
                    $sku = Sku::fromString($skuRaw);
                } catch (InvalidValueException $e) {
                    $errors[] = $e->getMessage();
                }
            }

            if ($nameRaw === '') {
                $errors[] = 'El campo Nombre es obligatorio.';
            }

            $barcode = null;

            if ($eanRaw !== '' && !ImportValueParser::isExplicitInternalEanMarker($eanRaw)) {
                try {
                    $barcode = Barcode::fromString($eanRaw);
                } catch (InvalidValueException $e) {
                    $errors[] = $e->getMessage();
                }
            }

            $unit = ImportValueParser::parseUnit($unitRaw);

            if ($unit === null) {
                $errors[] = sprintf('Unidad de medida no reconocida: "%s" (use und, kg, g, L, ml, paquete o caja).', $unitRaw);
            }

            $costUsd = ImportValueParser::parseMoneyUsd($costRaw);

            if ($costUsd === null) {
                $errors[] = sprintf('Costo USD invalido o negativo: "%s".', $costRaw);
            }

            $priceUsd = ImportValueParser::parseMoneyUsd($priceRaw);

            if ($priceUsd === null) {
                $errors[] = sprintf('Precio USD invalido o negativo: "%s".', $priceRaw);
            }

            $stockQty = $stockRaw === '' ? 0 : ImportValueParser::parseNonNegativeInt($stockRaw);

            if ($stockQty === null) {
                $errors[] = sprintf('Stock inicial invalido o negativo: "%s".', $stockRaw);
            }

            $minStockQty = $minStockRaw === '' ? 0 : ImportValueParser::parseNonNegativeInt($minStockRaw);

            if ($minStockQty === null) {
                $errors[] = sprintf('Stock minimo invalido o negativo: "%s".', $minStockRaw);
            }

            if (mb_strlen($descRaw) > 180) {
                $errors[] = 'La descripcion no puede superar los 180 caracteres.';
            }

            if ($sku !== null && isset($seenSkus[$sku->value])) {
                $errors[] = sprintf('SKU "%s" duplicado dentro del mismo archivo (fila %d).', $sku->value, $seenSkus[$sku->value]);
            }

            if ($barcode !== null && isset($seenBarcodes[$barcode->value])) {
                $errors[] = sprintf('EAN "%s" duplicado dentro del mismo archivo (fila %d).', $barcode->value, $seenBarcodes[$barcode->value]);
            }

            $identifier = $sku !== null ? $sku->value : ($skuRaw !== '' ? $skuRaw : $eanRaw);

            if ($errors !== []) {
                ++$errorCount;
                $previewRows[] = new ImportRowPreviewDTO(
                    rowNumber: $rowNumber,
                    status: 'ERROR',
                    identifier: $identifier,
                    name: $nameRaw,
                    errors: $errors,
                    normalized: [
                        'local_sku' => $skuRaw,
                        'barcode' => $eanRaw !== '' ? $eanRaw : null,
                        'name' => $nameRaw,
                    ],
                    existing: null,
                    defaultAction: 'error',
                );

                continue;
            }

            assert($sku !== null);

            $seenSkus[$sku->value] = $rowNumber;

            if ($barcode !== null) {
                $seenBarcodes[$barcode->value] = $rowNumber;
            }

            // Buscar duplicado en el inventario del comercio (por SKU o por EAN/UPC)
            $existingProduct = $this->tenantProductRepository->findBySku($tenantId, $sku);
            $matchedBy = 'SKU';

            if ($existingProduct === null && $barcode !== null) {
                $existingProduct = $this->tenantProductRepository->findByBarcode($tenantId, $barcode);
                $matchedBy = 'EAN/UPC';
            }

            $priceVes = $rate->convertUsdToVes($priceUsd);

            $normalized = [
                'local_sku' => $sku->value,
                'barcode' => $barcode?->value,
                'name' => $nameRaw,
                'description' => $descRaw !== '' ? $descRaw : null,
                'brand' => $brandRaw !== '' ? $brandRaw : null,
                'category' => $catRaw !== '' ? $catRaw : null,
                'unit_of_measure' => $unit->value,
                'unit_label' => $unit->shortLabel(),
                'cost_usd' => $costUsd->toDecimalString(),
                'sale_price_usd' => $priceUsd->toDecimalString(),
                'sale_price_ves' => $priceVes->toDecimalString(),
                'stock_quantity' => $stockQty,
                'min_stock_quantity' => $minStockQty,
                'storage_location' => $locationRaw !== '' ? mb_substr($locationRaw, 0, 80) : null,
            ];

            if ($existingProduct !== null) {
                ++$duplicateCount;
                $master = $existingProduct->masterProductId() !== null
                    ? $this->masterProductRepository->findById($existingProduct->masterProductId())
                    : null;
                $snap = $existingProduct->resolveSnapshot($master, $rate);

                $previewRows[] = new ImportRowPreviewDTO(
                    rowNumber: $rowNumber,
                    status: 'DUPLICATE',
                    identifier: $sku->value,
                    name: $nameRaw,
                    errors: [],
                    normalized: $normalized,
                    existing: [
                        'id' => $snap->tenantProductId->value,
                        'local_sku' => $snap->localSku->value,
                        'name' => $snap->name,
                        'sale_price_usd' => $snap->salePrice->usd->toDecimalString(),
                        'stock_quantity' => $snap->stockQuantity,
                        'matched_by' => $matchedBy,
                    ],
                    defaultAction: 'skip',
                );

                continue;
            }

            ++$validCount;
            $previewRows[] = new ImportRowPreviewDTO(
                rowNumber: $rowNumber,
                status: 'VALID',
                identifier: $sku->value,
                name: $nameRaw,
                errors: [],
                normalized: $normalized,
                existing: null,
                defaultAction: 'create',
            );
        }

        return new ImportPreviewResultDTO(
            catalogType: 'tenant',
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
            'sku' => ['sku', 'local_sku', 'codigo', 'codigo_sku'],
            'ean' => ['ean_upc', 'ean', 'upc', 'codigo_de_barras', 'barcode', 'codigo_barras'],
            'name' => ['nombre', 'producto', 'name', 'nombre_del_producto'],
            'description' => ['descripcion', 'descripcion_corta', 'description', 'detalle'],
            'brand' => ['marca', 'brand'],
            'category' => ['categoria', 'category', 'rubro'],
            'unit' => ['unidad', 'unidad_de_medida', 'unit', 'und'],
            'cost_usd' => ['costo_usd', 'costo', 'cost_usd', 'cost'],
            'price_usd' => ['precio_usd', 'precio', 'precio_venta', 'precio_venta_usd', 'sale_price_usd', 'price_usd'],
            'stock_initial' => ['stock_inicial', 'stock', 'cantidad', 'existencia', 'stock_quantity'],
            'stock_min' => ['stock_minimo', 'stock_min', 'minimo', 'min_stock', 'min_stock_quantity'],
            'location' => ['ubicacion', 'almacen', 'storage_location', 'ubicacion_almacen'],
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

        if (!isset($map['sku']) || !isset($map['name']) || !isset($map['cost_usd']) || !isset($map['price_usd'])) {
            throw new InvalidValueException(
                'El archivo no contiene las columnas obligatorias del Catálogo del Comercio (SKU, Nombre, Costo USD, Precio USD). Descarga la plantilla oficial.',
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
