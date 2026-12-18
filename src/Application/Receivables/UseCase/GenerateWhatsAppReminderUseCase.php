<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\WhatsAppReminderFormatterInterface;
use MultiPOS\Domain\Receivables\ValueObject\WhatsAppReminderPayload;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;

final readonly class GenerateWhatsAppReminderUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private CreditAccountRepositoryInterface $creditRepository,
        private CustomerRepositoryInterface $customerRepository,
        private SaleRepositoryInterface $saleRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private WhatsAppReminderFormatterInterface $formatter,
    ) {}

    public function execute(TenantId $tenantId, Uuid $creditAccountId): WhatsAppReminderPayload
    {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $account = $this->creditRepository->findById($tenantId, $creditAccountId);

        if ($account === null) {
            throw new EntityNotFoundException('CreditAccount', $creditAccountId->value);
        }

        if ($account->balanceUsd()->isZero()) {
            throw new DomainException(
                'La cuenta por cobrar ya se encuentra saldada; no aplica recordatorio de cobro.',
                'CREDIT_ALREADY_PAID',
            );
        }

        $customer = $this->customerRepository->findById($tenantId, $account->customerId());

        if ($customer === null) {
            throw new EntityNotFoundException('Customer', $account->customerId()->value);
        }

        $sale = $this->saleRepository->findById($tenantId, $account->saleId());
        $invoiceNumber = $sale !== null ? $sale->invoiceNumber() : $account->saleId()->value;
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        return $this->formatter->formatPaymentReminder(
            tenant: $tenant,
            customer: $customer,
            creditAccount: $account,
            invoiceNumber: $invoiceNumber,
            currentRate: $rate,
        );
    }
}
