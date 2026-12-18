<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\WhatsAppReminderFormatterInterface;
use MultiPOS\Domain\Receivables\ValueObject\WhatsAppReminderPayload;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;

final readonly class GenerateCustomerWhatsAppStatementUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private CustomerRepositoryInterface $customerRepository,
        private CreditAccountRepositoryInterface $creditRepository,
        private SaleRepositoryInterface $saleRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private WhatsAppReminderFormatterInterface $formatter,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $customerId): WhatsAppReminderPayload
    {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $customer = $this->customerRepository->findById($tenantId, $customerId);

        if ($customer === null) {
            throw new EntityNotFoundException('Customer', $customerId->value);
        }

        $accounts = $this->creditRepository->findByTenant($tenantId, null, $customerId, 500, 0);
        $openEntries = [];

        foreach ($accounts as $account) {
            if ($account->balanceUsd()->isZero()) {
                continue;
            }

            $sale = $this->saleRepository->findById($tenantId, $account->saleId());
            $openEntries[] = [
                'account' => $account,
                'invoiceNumber' => $sale !== null ? $sale->invoiceNumber() : $account->saleId()->value,
            ];
        }

        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        return $this->formatter->formatCustomerStatement(
            tenant: $tenant,
            customer: $customer,
            openAccounts: $openEntries,
            currentRate: $rate,
            now: $this->clock->now(),
        );
    }
}
