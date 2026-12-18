<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Sales\DTO\RecordSaleInput;
use MultiPOS\Application\Sales\DTO\RecordSaleResultDTO;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Sales\Entity\Payment;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Sales\Entity\SaleItem;
use MultiPOS\Domain\Sales\ValueObject\SaleStatus;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class RecordSaleUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private SaleRepositoryInterface $saleRepository,
        private CustomerRepositoryInterface $customerRepository,
        private CreditAccountRepositoryInterface $creditAccountRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $sellerUserId, RecordSaleInput $input): RecordSaleResultDTO
    {
        return $this->tx->transactional(function () use ($tenantId, $sellerUserId, $input): RecordSaleResultDTO {
            $customer = null;

            if ($input->customerId !== null) {
                $customer = $this->customerRepository->findById($tenantId, $input->customerId);

                if ($customer === null || !$customer->isActive()) {
                    throw new EntityNotFoundException('Customer', $input->customerId->value);
                }
            }

            $now = $this->clock->now();
            $rate = $this->getRateUseCase->execute($tenantId)->rate;
            $saleId = $this->uuidGenerator->generate();
            $invoiceNumber = $this->saleRepository->nextInvoiceNumber($tenantId);

            $saleItems = [];

            foreach ($input->items as $itemInput) {
                $product = $this->tenantProductRepository->findById($tenantId, $itemInput->tenantProductId);

                if ($product === null) {
                    throw new EntityNotFoundException('TenantProduct', $itemInput->tenantProductId->value);
                }

                $master = $product->masterProductId() !== null
                    ? $this->masterProductRepository->findById($product->masterProductId())
                    : null;
                $snapshot = $product->resolveSnapshot($master, $rate);

                $product->deductStock($itemInput->quantity, $now);
                $this->tenantProductRepository->save($product);

                $this->stockMovementRepository->save(new StockMovement(
                    id: $this->uuidGenerator->generate(),
                    tenantId: $tenantId,
                    tenantProductId: $product->id(),
                    type: StockMovementType::SALE,
                    quantityDelta: -$itemInput->quantity,
                    resultingStock: $product->stockQuantity(),
                    referenceId: $saleId,
                    performedByUserId: $sellerUserId,
                    notes: sprintf('Venta POS %s', $invoiceNumber),
                    createdAt: $now,
                ));

                $saleItems[] = new SaleItem(
                    id: $this->uuidGenerator->generate(),
                    tenantProductId: $product->id(),
                    skuSnapshot: $product->localSku(),
                    productNameSnapshot: $snapshot->name,
                    quantity: $itemInput->quantity,
                    unitCostUsd: $product->costUsd(),
                    unitPriceUsd: $product->salePriceUsd(),
                    unitPriceVes: $rate->convertUsdToVes($product->salePriceUsd()),
                );
            }

            $payments = [];

            foreach ($input->payments as $paymentInput) {
                $payments[] = Payment::create(
                    id: $this->uuidGenerator->generate(),
                    method: $paymentInput->method,
                    amount: $paymentInput->amount,
                    rate: $rate,
                    reference: $paymentInput->reference,
                );
            }

            $sale = new Sale(
                id: $saleId,
                tenantId: $tenantId,
                sellerUserId: $sellerUserId,
                customerId: $input->customerId,
                invoiceNumber: $invoiceNumber,
                appliedRate: $rate,
                items: $saleItems,
                payments: $payments,
                status: SaleStatus::COMPLETED,
                createdAt: $now,
            );

            $this->saleRepository->save($sale);

            $creditAccount = null;

            if ($sale->creditUsd()->isPositive() && $sale->customerId() !== null && $customer !== null) {
                $creditLimit = $customer->creditLimitUsd();

                if ($creditLimit !== null) {
                    $existingAccounts = $this->creditAccountRepository->findByTenant($tenantId, null, $customer->id(), 500, 0);
                    $currentDebtUsd = Money::zero(Currency::USD);

                    foreach ($existingAccounts as $existingAcc) {
                        $currentDebtUsd = $currentDebtUsd->add($existingAcc->balanceUsd());
                    }

                    $projectedDebt = $currentDebtUsd->add($sale->creditUsd());

                    if ($projectedDebt->isGreaterThan($creditLimit)) {
                        throw new DomainException(
                            sprintf(
                                'El credito solicitado (%s) supera el limite asignado al cliente (%s). Deuda actual: %s.',
                                $sale->creditUsd()->formatWithSymbol(),
                                $creditLimit->formatWithSymbol(),
                                $currentDebtUsd->formatWithSymbol(),
                            ),
                            'CREDIT_LIMIT_EXCEEDED',
                        );
                    }
                }

                $dueDate = $input->creditDueDate ?? $now->modify('+15 days');
                $creditAccount = new CreditAccount(
                    id: $this->uuidGenerator->generate(),
                    tenantId: $tenantId,
                    saleId: $sale->id(),
                    customerId: $sale->customerId(),
                    originalAmountUsd: $sale->creditUsd(),
                    balanceUsd: $sale->creditUsd(),
                    dueDate: $dueDate,
                    status: CreditStatus::OPEN,
                    payments: [],
                    createdAt: $now,
                );
                $this->creditAccountRepository->save($creditAccount);
            }

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                actorUserId: $sellerUserId,
                action: 'SALE_RECORDED',
                entityType: 'Sale',
                entityId: $sale->id()->value,
                metadata: [
                    'invoice_number' => $invoiceNumber,
                    'total_usd' => $sale->totalUsd()->toDecimalString(),
                    'total_ves' => $sale->totalVes()->toDecimalString(),
                    'rate' => $rate->toDecimalString(),
                ],
                occurredAt: $now,
            ));

            return new RecordSaleResultDTO($sale, $creditAccount);
        });
    }
}
