<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\Contract;

use DateTimeImmutable;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Receivables\ValueObject\WhatsAppReminderPayload;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Tenancy\Entity\Tenant;

interface WhatsAppReminderFormatterInterface
{
    public function formatPaymentReminder(
        Tenant $tenant,
        Customer $customer,
        CreditAccount $creditAccount,
        string $invoiceNumber,
        ExchangeRate $currentRate,
    ): WhatsAppReminderPayload;

    /**
     * @param list<array{account: CreditAccount, invoiceNumber: string}> $openAccounts
     */
    public function formatCustomerStatement(
        Tenant $tenant,
        Customer $customer,
        array $openAccounts,
        ExchangeRate $currentRate,
        DateTimeImmutable $now,
    ): WhatsAppReminderPayload;
}
