<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class CurateMasterProductUseCase
{
    public function __construct(
        private MasterProductRepositoryInterface $masterProductRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        UserRole $actorRole,
        Uuid $actorUserId,
        Uuid $masterProductId,
        VerificationStatus $decision,
        ?string $rejectionReason = null,
    ): MasterProduct {
        if (!$actorRole->canCurateMasterCatalog()) {
            throw new AuthorizationException('Solo un SUPER_ADMIN puede verificar o rechazar productos del Catalogo Maestro.');
        }

        $product = $this->masterProductRepository->findById($masterProductId);

        if ($product === null) {
            throw new EntityNotFoundException('MasterProduct', $masterProductId->value);
        }

        $now = $this->clock->now();

        if ($decision === VerificationStatus::REJECTED) {
            $trimmed = trim($rejectionReason ?? '');

            if ($trimmed === '') {
                throw new InvalidValueException('Debe indicar un motivo breve al rechazar un producto del Catalogo Maestro.');
            }

            $product->reject($now, $trimmed);
        } elseif ($decision === VerificationStatus::VERIFIED) {
            $product->verify($now);
        }

        $this->masterProductRepository->save($product);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: null,
            actorUserId: $actorUserId,
            action: 'MASTER_PRODUCT_CURATED',
            entityType: 'MasterProduct',
            entityId: $product->id()->value,
            metadata: [
                'barcode' => $product->barcode()->value,
                'name' => $product->name(),
                'decision' => $decision->value,
                'rejection_reason' => $product->rejectionReason(),
            ],
            occurredAt: $now,
        ));

        return $product;
    }
}
