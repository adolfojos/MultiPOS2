<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Receivables\DTO\CustomerCreditRecordDTO;
use MultiPOS\Application\Receivables\DTO\CustomerDetailDTO;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class GetCustomerDetailUseCase
{
    public function __construct(
        private CustomerRepositoryInterface $customerRepository,
        private CreditAccountRepositoryInterface $creditRepository,
        private SaleRepositoryInterface $saleRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $customerId): CustomerDetailDTO
    {
        $customer = $this->customerRepository->findById($tenantId, $customerId);

        if ($customer === null) {
            throw new EntityNotFoundException('Customer', $customerId->value);
        }

        $now = $this->clock->now();
        $rate = $this->getRateUseCase->execute($tenantId)->rate;
        $accounts = $this->creditRepository->findByTenant($tenantId, null, $customerId, 500, 0);

        $summary = ListCustomersUseCase::buildSummary($customer, $accounts, $rate, $now);
        $records = [];

        foreach ($accounts as $account) {
            $sale = $this->saleRepository->findById($tenantId, $account->saleId());
            $overdueDays = $account->effectiveStatusAt($now) === CreditStatus::OVERDUE
                ? (int) $account->dueDate()->diff($now)->days
                : 0;

            $records[] = new CustomerCreditRecordDTO(
                account: $account,
                invoiceNumber: $sale !== null ? $sale->invoiceNumber() : $account->saleId()->value,
                saleAppliedRate: $sale?->appliedRate(),
                overdueDays: $overdueDays,
            );
        }

        return new CustomerDetailDTO(
            summary: $summary,
            currentRate: $rate,
            credits: $records,
        );
    }
}
