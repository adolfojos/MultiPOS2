<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\UseCase;

use MultiPOS\Application\Sales\DTO\SaleHistoryItemDTO;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class GetSaleDetailUseCase
{
    public function __construct(
        private SaleRepositoryInterface $saleRepository,
        private CustomerRepositoryInterface $customerRepository,
        private CreditAccountRepositoryInterface $creditRepository,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $saleId): SaleHistoryItemDTO
    {
        $sale = $this->saleRepository->findById($tenantId, $saleId);

        if ($sale === null) {
            throw new EntityNotFoundException('Sale', $saleId->value);
        }

        $customer = $sale->customerId() !== null
            ? $this->customerRepository->findById($tenantId, $sale->customerId())
            : null;

        $creditAccount = $this->creditRepository->findBySaleId($tenantId, $saleId);

        return ListSalesUseCase::buildItem($sale, $customer, $creditAccount, $this->clock->now());
    }
}
