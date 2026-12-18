<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\ValueObject;

use MultiPOS\Domain\Shared\ValueObject\Currency;

enum PaymentMethod: string
{
    case CASH_USD = 'CASH_USD';
    case CASH_VES = 'CASH_VES';
    case PAGO_MOVIL = 'PAGO_MOVIL';
    case POS_CARD = 'POS_CARD';
    case BANK_TRANSFER = 'BANK_TRANSFER';
    case CREDIT = 'CREDIT';

    public function defaultCurrency(): Currency
    {
        return match ($this) {
            self::CASH_USD, self::CREDIT => Currency::USD,
            self::CASH_VES, self::PAGO_MOVIL, self::POS_CARD, self::BANK_TRANSFER => Currency::VES,
        };
    }

    public function isCredit(): bool
    {
        return $this === self::CREDIT;
    }

    public function label(): string
    {
        return match ($this) {
            self::CASH_USD => 'Efectivo USD',
            self::CASH_VES => 'Efectivo Bs.',
            self::PAGO_MOVIL => 'Pago Movil',
            self::POS_CARD => 'Punto de Venta',
            self::BANK_TRANSFER => 'Transferencia Bancaria',
            self::CREDIT => 'Credito',
        };
    }
}
