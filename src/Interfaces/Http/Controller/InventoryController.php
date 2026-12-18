<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use DateTimeImmutable;
use MultiPOS\Application\Inventory\DTO\AdoptMasterProductInput;
use MultiPOS\Application\Inventory\DTO\CreateCustomProductInput;
use MultiPOS\Application\Inventory\DTO\UpdateTenantProductInput;
use MultiPOS\Application\Inventory\UseCase\AdoptMasterProductUseCase;
use MultiPOS\Application\Inventory\UseCase\CreateCustomTenantProductUseCase;
use MultiPOS\Application\Inventory\UseCase\ListInventoryWithAuditUseCase;
use MultiPOS\Application\Inventory\UseCase\ListProductStockMovementsUseCase;
use MultiPOS\Application\Inventory\UseCase\ListTenantInventoryUseCase;
use MultiPOS\Application\Inventory\UseCase\ScanOrLookupProductUseCase;
use MultiPOS\Application\Inventory\UseCase\UpdateTenantProductUseCase;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class InventoryController
{
    public function __construct(
        private ListTenantInventoryUseCase $listUseCase,
        private ListInventoryWithAuditUseCase $listWithAuditUseCase,
        private ListProductStockMovementsUseCase $listMovementsUseCase,
        private ScanOrLookupProductUseCase $scanUseCase,
        private AdoptMasterProductUseCase $adoptUseCase,
        private CreateCustomTenantProductUseCase $createCustomUseCase,
        private UpdateTenantProductUseCase $updateUseCase,
    ) {}

    public function list(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $onlyActive = $request->queryParam('only_active') === '1';
        $search = $request->queryParam('q');
        $stockStatus = $request->queryParam('stock_status') ?? 'all';

        $result = $this->listWithAuditUseCase->execute(
            tenantId: $tenantId,
            onlyActive: $onlyActive,
            stockStatus: $stockStatus,
            search: $search,
        );

        return JsonResponder::ok(
            data: array_map(
                static fn($item): array => JsonResponder::inventoryListItem($item),
                $result->items,
            ),
            statusCode: 200,
            meta: [
                'summary' => JsonResponder::inventorySummary($result->summary),
            ],
        );
    }

    public function lowStock(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $snapshots = $this->listUseCase->execute($tenantId, true, true);

        return JsonResponder::ok(array_map(
            static fn($s): array => JsonResponder::productSnapshot($s),
            $snapshots,
        ));
    }

    public function movements(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $productId = Uuid::fromString($request->routeParam('id'));

        $typeRaw = $request->queryParam('type');
        $type = null;

        if ($typeRaw !== null && trim($typeRaw) !== '') {
            $type = StockMovementType::tryFrom(strtoupper(trim($typeRaw)));

            if ($type === null) {
                throw new InvalidValueException(sprintf('Tipo de movimiento invalido: "%s".', $typeRaw));
            }
        }

        $fromRaw = $request->queryParam('from');
        $toRaw = $request->queryParam('to');
        $range = null;

        if (($fromRaw !== null && trim($fromRaw) !== '') || ($toRaw !== null && trim($toRaw) !== '')) {
            $fromDate = $fromRaw !== null && trim($fromRaw) !== ''
                ? $this->parseDateBound($fromRaw, false)
                : new DateTimeImmutable('1970-01-01 00:00:00');
            $toDate = $toRaw !== null && trim($toRaw) !== ''
                ? $this->parseDateBound($toRaw, true)
                : new DateTimeImmutable('2099-12-31 23:59:59');
            $range = new DateRange($fromDate, $toDate);
        }

        $limit = max(1, min(300, (int) ($request->queryParam('limit') ?? '100')));
        $result = $this->listMovementsUseCase->execute($tenantId, $productId, $type, $range, $limit);

        return JsonResponder::ok([
            'product' => JsonResponder::productSnapshot($result->snapshot),
            'movements' => array_map(
                static fn($m): array => JsonResponder::stockMovementDetail($m),
                $result->movements,
            ),
        ]);
    }

    public function scanBarcode(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $barcode = Barcode::fromString($request->routeParam('barcode'));

        $result = $this->scanUseCase->execute($tenantId, $barcode);

        return JsonResponder::ok([
            'match_type' => $result->matchType,
            'local_product' => $result->localProduct !== null ? JsonResponder::productSnapshot($result->localProduct) : null,
            'master_candidate' => $result->masterCandidate !== null ? JsonResponder::masterProduct($result->masterCandidate) : null,
        ]);
    }

    public function adoptFromMaster(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();

        $explicitPriceRaw = InputValidator::optionalString($request->body, 'sale_price_usd');
        $marginRaw = InputValidator::optionalString($request->body, 'profit_margin_percent') ?? '30.00';

        $input = new AdoptMasterProductInput(
            masterProductId: Uuid::fromString(InputValidator::requireString($request->body, 'master_product_id')),
            localSku: Sku::fromString(InputValidator::requireString($request->body, 'local_sku')),
            costUsd: Money::fromDecimalString(InputValidator::requireString($request->body, 'cost_usd'), Currency::USD),
            profitMargin: Percentage::fromDecimalString($marginRaw),
            explicitSalePriceUsd: $explicitPriceRaw !== null ? Money::fromDecimalString($explicitPriceRaw, Currency::USD) : null,
            initialStock: InputValidator::requireInt($request->body, 'stock_quantity'),
            minStock: InputValidator::optionalInt($request->body, 'min_stock_quantity') ?? 0,
            customDescription: InputValidator::optionalString($request->body, 'custom_description')
                ?? InputValidator::optionalString($request->body, 'description'),
            customImageUrl: InputValidator::optionalString($request->body, 'custom_image_url')
                ?? InputValidator::optionalString($request->body, 'image_url'),
            storageLocation: InputValidator::optionalString($request->body, 'storage_location'),
        );

        $snapshot = $this->adoptUseCase->execute($tenantId, $context->userId(), $input);

        return JsonResponder::ok(JsonResponder::productSnapshot($snapshot), 201);
    }

    public function createCustom(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();

        $unitRaw = InputValidator::optionalString($request->body, 'unit_of_measure') ?? 'UNIT';
        $unit = UnitOfMeasure::tryFrom($unitRaw);

        if ($unit === null) {
            throw new InvalidValueException(sprintf('Unidad de medida invalida: "%s".', $unitRaw));
        }

        $barcodeRaw = InputValidator::optionalString($request->body, 'custom_barcode');
        $explicitPriceRaw = InputValidator::optionalString($request->body, 'sale_price_usd');
        $marginRaw = InputValidator::optionalString($request->body, 'profit_margin_percent') ?? '30.00';

        $input = new CreateCustomProductInput(
            localSku: Sku::fromString(InputValidator::requireString($request->body, 'local_sku')),
            customName: InputValidator::requireString($request->body, 'custom_name'),
            customBarcode: $barcodeRaw !== null ? Barcode::fromString($barcodeRaw) : null,
            customBrand: InputValidator::optionalString($request->body, 'custom_brand'),
            unitOfMeasure: $unit,
            customCategory: InputValidator::optionalString($request->body, 'custom_category'),
            costUsd: Money::fromDecimalString(InputValidator::requireString($request->body, 'cost_usd'), Currency::USD),
            profitMargin: Percentage::fromDecimalString($marginRaw),
            explicitSalePriceUsd: $explicitPriceRaw !== null ? Money::fromDecimalString($explicitPriceRaw, Currency::USD) : null,
            initialStock: InputValidator::requireInt($request->body, 'stock_quantity'),
            minStock: InputValidator::optionalInt($request->body, 'min_stock_quantity') ?? 0,
            customDescription: InputValidator::optionalString($request->body, 'custom_description')
                ?? InputValidator::optionalString($request->body, 'description'),
            customImageUrl: InputValidator::optionalString($request->body, 'custom_image_url')
                ?? InputValidator::optionalString($request->body, 'image_url'),
            storageLocation: InputValidator::optionalString($request->body, 'storage_location'),
        );

        $snapshot = $this->createCustomUseCase->execute($tenantId, $context->userId(), $input);

        return JsonResponder::ok(JsonResponder::productSnapshot($snapshot), 201);
    }

    public function update(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();
        $productId = Uuid::fromString($request->routeParam('id'));

        $costRaw = InputValidator::optionalString($request->body, 'cost_usd');
        $marginRaw = InputValidator::optionalString($request->body, 'profit_margin_percent');
        $salePriceRaw = InputValidator::optionalString($request->body, 'sale_price_usd');

        $hasDescription = array_key_exists('custom_description', $request->body) || array_key_exists('description', $request->body);
        $descriptionVal = array_key_exists('custom_description', $request->body)
            ? InputValidator::optionalString($request->body, 'custom_description')
            : InputValidator::optionalString($request->body, 'description');

        $hasImageUrl = array_key_exists('custom_image_url', $request->body) || array_key_exists('image_url', $request->body);
        $imageUrlVal = array_key_exists('custom_image_url', $request->body)
            ? InputValidator::optionalString($request->body, 'custom_image_url')
            : InputValidator::optionalString($request->body, 'image_url');

        $hasStorageLocation = array_key_exists('storage_location', $request->body);
        $hasCategory = array_key_exists('custom_category', $request->body);
        $hasBrand = array_key_exists('custom_brand', $request->body);

        $unitRaw = InputValidator::optionalString($request->body, 'unit_of_measure');
        $unit = null;

        if ($unitRaw !== null) {
            $unit = UnitOfMeasure::tryFrom($unitRaw);

            if ($unit === null) {
                throw new InvalidValueException(sprintf('Unidad de medida invalida: "%s".', $unitRaw));
            }
        }

        $movementTypeRaw = InputValidator::optionalString($request->body, 'movement_type');
        $movementType = null;

        if ($movementTypeRaw !== null) {
            $movementType = StockMovementType::tryFrom(strtoupper(trim($movementTypeRaw)));

            if ($movementType === null) {
                throw new InvalidValueException(sprintf('Tipo de movimiento invalido: "%s".', $movementTypeRaw));
            }
        }

        $notesVal = array_key_exists('notes', $request->body)
            ? (InputValidator::optionalString($request->body, 'notes') ?? '')
            : 'Actualizacion manual de inventario';

        $input = new UpdateTenantProductInput(
            costUsd: $costRaw !== null ? Money::fromDecimalString($costRaw, Currency::USD) : null,
            profitMargin: $marginRaw !== null ? Percentage::fromDecimalString($marginRaw) : null,
            salePriceUsd: $salePriceRaw !== null ? Money::fromDecimalString($salePriceRaw, Currency::USD) : null,
            stockQuantity: InputValidator::optionalInt($request->body, 'stock_quantity'),
            minStockQuantity: InputValidator::optionalInt($request->body, 'min_stock_quantity'),
            active: InputValidator::optionalBool($request->body, 'active'),
            notes: $notesVal,
            hasDescription: $hasDescription,
            customDescription: $descriptionVal,
            hasImageUrl: $hasImageUrl,
            customImageUrl: $imageUrlVal,
            hasStorageLocation: $hasStorageLocation,
            storageLocation: InputValidator::optionalString($request->body, 'storage_location'),
            hasCategory: $hasCategory,
            customCategory: InputValidator::optionalString($request->body, 'custom_category'),
            hasBrand: $hasBrand,
            customBrand: InputValidator::optionalString($request->body, 'custom_brand'),
            customUnitOfMeasure: $unit,
            movementType: $movementType,
        );

        $snapshot = $this->updateUseCase->execute($tenantId, $productId, $context->userId(), $input);

        return JsonResponder::ok(JsonResponder::productSnapshot($snapshot));
    }

    private function parseDateBound(string $raw, bool $endOfDay): DateTimeImmutable
    {
        $trimmed = trim($raw);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            return new DateTimeImmutable($trimmed . ($endOfDay ? ' 23:59:59' : ' 00:00:00'));
        }

        return new DateTimeImmutable($trimmed);
    }
}
