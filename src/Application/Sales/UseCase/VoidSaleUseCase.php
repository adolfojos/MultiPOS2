<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class VoidSaleUseCase
{
    public function __construct(
        private SaleRepositoryInterface $saleRepository,
        private TenantProductRepositoryInterface $tenantProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private CreditAccountRepositoryInterface $creditAccountRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $saleId, Uuid $actorUserId, ?string $reason = null): Sale
    {
        $effectiveReason = $reason !== null && trim($reason) !== ''
            ? trim($reason)
            : 'Anulacion administrativa';

        return $this->tx->transactional(function () use ($tenantId, $saleId, $actorUserId, $effectiveReason): Sale {
            $sale = $this->saleRepository->findById($tenantId, $saleId);

            if ($sale === null) {
                throw new EntityNotFoundException('Sale', $saleId->value);
            }

            $creditAccount = $this->creditAccountRepository->findBySaleId($tenantId, $saleId);

            if ($creditAccount !== null && $creditAccount->payments() !== []) {
                throw new DomainException(
                    'No se puede anular una venta a credito que ya registra abonos aplicados.',
                    'VOID_BLOCKED_BY_CREDIT_PAYMENTS',
                );
            }

            $now = $this->clock->now();
            $sale->void($actorUserId, $effectiveReason, $now);

            if ($creditAccount !== null) {
                $this->creditAccountRepository->deleteBySaleId($tenantId, $saleId);
            }

            foreach ($sale->items() as $item) {
                $product = $this->tenantProductRepository->findById($tenantId, $item->tenantProductId);

                if ($product !== null) {
                    $product->restock($item->quantity, $now);
                    $this->tenantProductRepository->save($product);

                    $this->stockMovementRepository->save(new StockMovement(
                        id: $this->uuidGenerator->generate(),
                        tenantId: $tenantId,
                        tenantProductId: $product->id(),
                        type: StockMovementType::VOID_RESTOCK,
                        quantityDelta: $item->quantity,
                        resultingStock: $product->stockQuantity(),
                        referenceId: $sale->id(),
                        performedByUserId: $actorUserId,
                        notes: sprintf('Reposicion automatica por anulacion de %s: %s', $sale->invoiceNumber(), $effectiveReason),
                        createdAt: $now,
                    ));
                }
            }

            $this->saleRepository->save($sale);

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                actorUserId: $actorUserId,
                action: 'SALE_VOIDED',
                entityType: 'Sale',
                entityId: $sale->id()->value,
                metadata: [
                    'invoice_number' => $sale->invoiceNumber(),
                    'reason' => $effectiveReason,
                    'credit_removed' => $creditAccount !== null,
                ],
                occurredAt: $now,
            ));

            return $sale;
        });
    }
}
