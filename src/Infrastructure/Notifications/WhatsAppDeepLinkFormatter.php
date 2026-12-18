<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Notifications;

use DateTimeImmutable;
use MultiPOS\Domain\Receivables\Contract\WhatsAppReminderFormatterInterface;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Receivables\ValueObject\WhatsAppReminderPayload;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Tenancy\Entity\Tenant;

final readonly class WhatsAppDeepLinkFormatter implements WhatsAppReminderFormatterInterface
{
    public function formatPaymentReminder(
        Tenant $tenant,
        Customer $customer,
        CreditAccount $creditAccount,
        string $invoiceNumber,
        ExchangeRate $currentRate,
    ): WhatsAppReminderPayload {
        $phone = $customer->whatsappPhone();

        if ($phone === null) {
            throw new InvalidValueException('El cliente no tiene un numero de WhatsApp registrado.');
        }

        $balance = $creditAccount->balanceAtRate($currentRate);

        $lines = [
            sprintf('Hola %s,', $customer->fullName()),
            sprintf('Le saludamos de *%s*.', $tenant->businessName()),
            sprintf(
                'Recordatorio de pago pendiente correspondiente al comprobante *%s* (vence el %s):',
                $invoiceNumber,
                $creditAccount->dueDate()->format('d/m/Y'),
            ),
            sprintf('- Saldo pendiente USD: *%s*', $balance->usd->formatWithSymbol()),
            sprintf(
                '- Equivalente VES (tasa %s): *%s*',
                $currentRate->toDecimalString(),
                $balance->ves->formatWithSymbol(),
            ),
        ];

        $this->appendBankDetails($lines, $tenant);
        $lines[] = '';
        $lines[] = 'Por favor envie su comprobante por este medio. Muchas gracias.';

        $message = implode("\n", $lines);
        $deepLink = sprintf('https://wa.me/%s?text=%s', $phone->toWhatsAppDigits(), rawurlencode($message));

        return new WhatsAppReminderPayload(
            phoneNumber: $phone,
            message: $message,
            deepLinkUrl: $deepLink,
        );
    }

    public function formatCustomerStatement(
        Tenant $tenant,
        Customer $customer,
        array $openAccounts,
        ExchangeRate $currentRate,
        DateTimeImmutable $now,
    ): WhatsAppReminderPayload {
        $phone = $customer->whatsappPhone();

        if ($phone === null) {
            throw new InvalidValueException('El cliente no tiene un numero de WhatsApp registrado.');
        }

        $lines = [
            sprintf('Hola %s,', $customer->fullName()),
            sprintf('Le saludamos de *%s*.', $tenant->businessName()),
        ];

        if ($openAccounts === []) {
            $lines[] = 'Actualmente su cuenta se encuentra al dia sin saldos pendientes. ¡Gracias por preferirnos!';
        } else {
            $totalUsd = Money::zero(Currency::USD);
            $lines[] = 'Le compartimos su *estado de cuenta actualizado* (deuda pactada en USD):';

            foreach ($openAccounts as $entry) {
                $account = $entry['account'];
                $totalUsd = $totalUsd->add($account->balanceUsd());
                $statusTag = $account->effectiveStatusAt($now) === CreditStatus::OVERDUE ? ' [VENCIDA]' : '';
                $lines[] = sprintf(
                    '• Comprobante *%s*: %s (vence %s)%s',
                    $entry['invoiceNumber'],
                    $account->balanceUsd()->formatWithSymbol(),
                    $account->dueDate()->format('d/m/Y'),
                    $statusTag,
                );
            }

            $totalBimonetary = BimonetaryAmount::fromUsd($totalUsd, $currentRate);
            $lines[] = '';
            $lines[] = sprintf('*Total pendiente USD:* %s', $totalBimonetary->usd->formatWithSymbol());
            $lines[] = sprintf(
                '*Equivalente en Bs. (tasa BCV/Ref %s):* %s',
                $currentRate->toDecimalString(),
                $totalBimonetary->ves->formatWithSymbol(),
            );

            $this->appendBankDetails($lines, $tenant);
            $lines[] = '';
            $lines[] = 'Por favor envie su comprobante al realizar su abono. ¡Muchas gracias!';
        }

        $message = implode("\n", $lines);
        $deepLink = sprintf('https://wa.me/%s?text=%s', $phone->toWhatsAppDigits(), rawurlencode($message));

        return new WhatsAppReminderPayload(
            phoneNumber: $phone,
            message: $message,
            deepLinkUrl: $deepLink,
        );
    }

    /**
     * @param list<string> $lines
     */
    private function appendBankDetails(array &$lines, Tenant $tenant): void
    {
        $bankAccounts = $tenant->bankAccounts();

        if ($bankAccounts === []) {
            return;
        }

        $lines[] = '';
        $lines[] = '*Datos para realizar su pago:*';

        foreach ($bankAccounts as $account) {
            $lines[] = sprintf(
                '• %s (%s) | %s | %s | %s',
                $account->channel,
                $account->bankName,
                $account->accountOrPhone,
                $account->holderDocument,
                $account->holderName,
            );
        }
    }
}
