<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\UseCase;

use MultiPOS\Application\Import\DTO\ImportCommitResultDTO;
use MultiPOS\Application\Import\DTO\ImportCommitRowIssueDTO;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use Throwable;

final readonly class CommitTenantCatalogImportUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function execute(TenantId $tenantId, Uuid $actorUserId, array $rows, string $sourceFilename = 'import.xlsx'): ImportCommitResultDTO
    {
        return $this->tx->transactional(function () use ($tenantId, $actorUserId, $rows, $sourceFilename): ImportCommitResultDTO {
            $now = $this->clock->now();
            $created = 0;
            $updated = 0;
            $stockAdded = 0;
            $skipped = 0;
            $errors = 0;
            /** @var list<ImportCommitRowIssueDTO> $issues */
            $issues = [];

            foreach ($rows as $row) {
                $rowNumber = is_int($row['row_number'] ?? null) ? $row['row_number'] : 0;
                $action = strtolower(is_string($row['action'] ?? null) ? $row['action'] : 'skip');
                $skuRaw = is_string($row['local_sku'] ?? null) ? trim($row['local_sku']) : '';
                $nameRaw = is_string($row['name'] ?? null) ? trim($row['name']) : '';
                $preErrors = is_array($row['errors'] ?? null) ? $row['errors'] : [];

                if ($action === 'error') {
                    ++$errors;
                    $reason = $preErrors !== []
                        ? implode(' | ', array_map(static fn(mixed $e): string => is_scalar($e) ? (string) $e : '', $preErrors))
                        : 'Fila con error de validacion.';
                    $issues[] = new ImportCommitRowIssueDTO($rowNumber, $skuRaw, $nameRaw, 'ERROR', $reason);

                    continue;
                }

                if ($action === 'skip') {
                    ++$skipped;
                    $issues[] = new ImportCommitRowIssueDTO($rowNumber, $skuRaw, $nameRaw, 'SKIPPED', 'Omitida por decision del usuario (duplicado).');

                    continue;
                }

                try {
                    $sku = Sku::fromString($skuRaw);
                    $barcodeRaw = is_string($row['barcode'] ?? null) && trim($row['barcode']) !== '' ? trim($row['barcode']) : null;
                    $barcode = $barcodeRaw !== null ? Barcode::fromString($barcodeRaw) : null;
                    $unitRaw = is_string($row['unit_of_measure'] ?? null) ? $row['unit_of_measure'] : 'UNIT';
                    $unit = UnitOfMeasure::from($unitRaw);
                    $costUsd = Money::fromDecimalString(is_string($row['cost_usd'] ?? null) ? $row['cost_usd'] : '0.00', Currency::USD);
                    $priceUsd = Money::fromDecimalString(is_string($row['sale_price_usd'] ?? null) ? $row['sale_price_usd'] : '0.00', Currency::USD);
                    $stockQty = is_int($row['stock_quantity'] ?? null) ? $row['stock_quantity'] : 0;
                    $minStockQty = is_int($row['min_stock_quantity'] ?? null) ? $row['min_stock_quantity'] : 0;
                    $desc = is_string($row['description'] ?? null) && trim($row['description']) !== '' ? trim($row['description']) : null;
                    $brand = is_string($row['brand'] ?? null) && trim($row['brand']) !== '' ? trim($row['brand']) : null;
                    $category = is_string($row['category'] ?? null) && trim($row['category']) !== '' ? trim($row['category']) : null;
                    $location = is_string($row['storage_location'] ?? null) && trim($row['storage_location']) !== '' ? trim($row['storage_location']) : null;

                    $existing = $this->tenantProductRepository->findBySku($tenantId, $sku);

                    if ($existing === null && $barcode !== null) {
                        $existing = $this->tenantProductRepository->findByBarcode($tenantId, $barcode);
                    }

                    if ($action === 'create') {
                        if ($existing !== null) {
                            ++$skipped;
                            $issues[] = new ImportCommitRowIssueDTO($rowNumber, $sku->value, $nameRaw, 'SKIPPED', 'Ya existia en el inventario al confirmar la importacion.');

                            continue;
                        }

                        $masterMatch = $barcode !== null ? $this->masterProductRepository->findByBarcode($barcode) : null;
                        $alreadyAdoptedMaster = $masterMatch !== null
                            && $this->tenantProductRepository->findByMasterProductId($tenantId, $masterMatch->id()) !== null;

                        if ($masterMatch !== null && !$alreadyAdoptedMaster) {
                            $product = TenantProduct::adoptFromMaster(
                                id: $this->uuidGenerator->generate(),
                                tenantId: $tenantId,
                                masterProduct: $masterMatch,
                                localSku: $sku,
                                costUsd: $costUsd,
                                profitMargin: Percentage::zero(),
                                explicitSalePriceUsd: $priceUsd,
                                initialStock: $stockQty,
                                minStock: $minStockQty,
                                now: $now,
                                customDescription: $desc,
                                storageLocation: $location,
                            );
                        } else {
                            $product = TenantProduct::createCustom(
                                id: $this->uuidGenerator->generate(),
                                tenantId: $tenantId,
                                localSku: $sku,
                                customName: $nameRaw,
                                customBarcode: $barcode,
                                customBrand: $brand,
                                unitOfMeasure: $unit,
                                customCategory: $category,
                                costUsd: $costUsd,
                                profitMargin: Percentage::zero(),
                                explicitSalePriceUsd: $priceUsd,
                                initialStock: $stockQty,
                                minStock: $minStockQty,
                                now: $now,
                                customDescription: $desc,
                                storageLocation: $location,
                            );
                        }

                        $this->tenantProductRepository->save($product);

                        if ($stockQty > 0) {
                            $this->stockMovementRepository->save(new StockMovement(
                                id: $this->uuidGenerator->generate(),
                                tenantId: $tenantId,
                                tenantProductId: $product->id(),
                                type: StockMovementType::INITIAL,
                                quantityDelta: $stockQty,
                                resultingStock: $stockQty,
                                referenceId: null,
                                performedByUserId: $actorUserId,
                                notes: sprintf('Importacion masiva (%s)', $sourceFilename),
                                createdAt: $now,
                            ));
                        }

                        ++$created;

                        continue;
                    }

                    if ($existing === null) {
                        ++$errors;
                        $issues[] = new ImportCommitRowIssueDTO($rowNumber, $sku->value, $nameRaw, 'ERROR', 'No se encontro el producto existente para actualizar.');

                        continue;
                    }

                    $existing->updatePricingBySalePrice($costUsd, $priceUsd, $now);
                    $existing->updateMinStock($minStockQty, $now);
                    $existing->updatePresentation(
                        hasDescription: $desc !== null,
                        customDescription: $desc,
                        hasImageUrl: false,
                        customImageUrl: null,
                        hasStorageLocation: $location !== null,
                        storageLocation: $location,
                        hasCategory: $category !== null,
                        customCategory: $category,
                        hasBrand: $brand !== null,
                        customBrand: $brand,
                        customUnitOfMeasure: $unit,
                        at: $now,
                        hasName: $nameRaw !== '',
                        customName: $nameRaw,
                    );

                    if ($action === 'add_stock' && $stockQty > 0) {
                        $existing->restock($stockQty, $now);
                        $this->tenantProductRepository->save($existing);

                        $this->stockMovementRepository->save(new StockMovement(
                            id: $this->uuidGenerator->generate(),
                            tenantId: $tenantId,
                            tenantProductId: $existing->id(),
                            type: StockMovementType::PURCHASE,
                            quantityDelta: $stockQty,
                            resultingStock: $existing->stockQuantity(),
                            referenceId: null,
                            performedByUserId: $actorUserId,
                            notes: sprintf('Reposicion por importacion masiva (%s)', $sourceFilename),
                            createdAt: $now,
                        ));

                        ++$stockAdded;
                    } else {
                        $this->tenantProductRepository->save($existing);
                        ++$updated;
                    }
                } catch (Throwable $e) {
                    ++$errors;
                    $issues[] = new ImportCommitRowIssueDTO($rowNumber, $skuRaw, $nameRaw, 'ERROR', $e->getMessage());
                }
            }

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                actorUserId: $actorUserId,
                action: 'INVENTORY_BULK_IMPORTED',
                entityType: 'TenantProduct',
                entityId: null,
                metadata: [
                    'filename' => $sourceFilename,
                    'created' => $created,
                    'updated' => $updated,
                    'stock_added' => $stockAdded,
                    'skipped' => $skipped,
                    'errors' => $errors,
                ],
                occurredAt: $now,
            ));

            return new ImportCommitResultDTO(
                createdCount: $created,
                updatedCount: $updated,
                stockAddedCount: $stockAdded,
                skippedCount: $skipped,
                errorCount: $errors,
                issues: $issues,
            );
        });
    }
}
