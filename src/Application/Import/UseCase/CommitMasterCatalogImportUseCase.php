<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\UseCase;

use MultiPOS\Application\Import\DTO\ImportCommitResultDTO;
use MultiPOS\Application\Import\DTO\ImportCommitRowIssueDTO;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use Throwable;

final readonly class CommitMasterCatalogImportUseCase
{
    public function __construct(
        private MasterProductRepositoryInterface $masterProductRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function execute(UserRole $actorRole, Uuid $actorUserId, array $rows, string $sourceFilename = 'import_master.xlsx'): ImportCommitResultDTO
    {
        if (!$actorRole->canCurateMasterCatalog()) {
            throw new AuthorizationException('Solo un SUPER_ADMIN puede importar productos en el Catalogo Maestro Global.');
        }

        return $this->tx->transactional(function () use ($actorUserId, $rows, $sourceFilename): ImportCommitResultDTO {
            $now = $this->clock->now();
            $created = 0;
            $updated = 0;
            $skipped = 0;
            $errors = 0;
            /** @var list<ImportCommitRowIssueDTO> $issues */
            $issues = [];

            foreach ($rows as $row) {
                $rowNumber = is_int($row['row_number'] ?? null) ? $row['row_number'] : 0;
                $action = strtolower(is_string($row['action'] ?? null) ? $row['action'] : 'skip');
                $eanRaw = is_string($row['barcode'] ?? null) ? trim($row['barcode']) : '';
                $nameRaw = is_string($row['name'] ?? null) ? trim($row['name']) : '';
                $preErrors = is_array($row['errors'] ?? null) ? $row['errors'] : [];

                if ($action === 'error') {
                    ++$errors;
                    $reason = $preErrors !== []
                        ? implode(' | ', array_map(static fn(mixed $e): string => is_scalar($e) ? (string) $e : '', $preErrors))
                        : 'Fila con error de validacion.';
                    $issues[] = new ImportCommitRowIssueDTO($rowNumber, $eanRaw !== '' ? $eanRaw : 'Sin EAN', $nameRaw, 'ERROR', $reason);

                    continue;
                }

                if ($action === 'skip') {
                    ++$skipped;
                    $issues[] = new ImportCommitRowIssueDTO($rowNumber, $eanRaw !== '' ? $eanRaw : 'Sin EAN', $nameRaw, 'SKIPPED', 'Omitida por decision del usuario (duplicado).');

                    continue;
                }

                try {
                    $isInternal = (bool) ($row['internal_without_ean'] ?? false);
                    $brand = is_string($row['brand'] ?? null) ? trim($row['brand']) : '';
                    $category = is_string($row['base_category'] ?? null) ? trim($row['base_category']) : '';
                    $desc = is_string($row['description'] ?? null) && trim($row['description']) !== '' ? trim($row['description']) : null;
                    $unitRaw = is_string($row['unit_of_measure'] ?? null) ? $row['unit_of_measure'] : 'UNIT';
                    $unit = UnitOfMeasure::from($unitRaw);
                    $statusRaw = is_string($row['verification_status'] ?? null) ? $row['verification_status'] : VerificationStatus::VERIFIED->value;
                    $status = VerificationStatus::from($statusRaw);

                    $id = $this->uuidGenerator->generate();
                    $barcode = $isInternal ? Barcode::internalFromUuid($id) : Barcode::fromString($eanRaw);
                    $existing = !$isInternal ? $this->masterProductRepository->findByBarcode($barcode) : null;

                    if ($action === 'create') {
                        if ($existing !== null) {
                            ++$skipped;
                            $issues[] = new ImportCommitRowIssueDTO($rowNumber, $barcode->value, $nameRaw, 'SKIPPED', 'El EAN ya existia en el Catalogo Maestro.');

                            continue;
                        }

                        $product = new MasterProduct(
                            id: $id,
                            barcode: $barcode,
                            name: $nameRaw,
                            brand: $brand,
                            unitOfMeasure: $unit,
                            baseCategory: $category,
                            imageUrl: null,
                            verificationStatus: $status,
                            createdAt: $now,
                            updatedAt: $now,
                            shortDescription: $desc,
                            proposedByTenantId: null,
                            rejectionReason: null,
                        );
                        $this->masterProductRepository->save($product);
                        ++$created;

                        continue;
                    }

                    if ($existing === null) {
                        ++$errors;
                        $issues[] = new ImportCommitRowIssueDTO($rowNumber, $barcode->value, $nameRaw, 'ERROR', 'No se encontro el producto maestro para actualizar.');

                        continue;
                    }

                    $existing->updateDetails(
                        name: $nameRaw,
                        brand: $brand,
                        unitOfMeasure: $unit,
                        baseCategory: $category,
                        imageUrl: $existing->imageUrl(),
                        at: $now,
                        shortDescription: $desc ?? $existing->shortDescription(),
                    );

                    if ($status === VerificationStatus::VERIFIED) {
                        $existing->verify($now);
                    }

                    $this->masterProductRepository->save($existing);
                    ++$updated;
                } catch (Throwable $e) {
                    ++$errors;
                    $issues[] = new ImportCommitRowIssueDTO($rowNumber, $eanRaw !== '' ? $eanRaw : 'Sin EAN', $nameRaw, 'ERROR', $e->getMessage());
                }
            }

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: null,
                actorUserId: $actorUserId,
                action: 'MASTER_CATALOG_BULK_IMPORTED',
                entityType: 'MasterProduct',
                entityId: null,
                metadata: [
                    'filename' => $sourceFilename,
                    'created' => $created,
                    'updated' => $updated,
                    'skipped' => $skipped,
                    'errors' => $errors,
                ],
                occurredAt: $now,
            ));

            return new ImportCommitResultDTO(
                createdCount: $created,
                updatedCount: $updated,
                stockAddedCount: 0,
                skippedCount: $skipped,
                errorCount: $errors,
                issues: $issues,
            );
        });
    }
}
