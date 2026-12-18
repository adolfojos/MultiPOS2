<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Inventory\ValueObject;

enum StockMovementType: string
{
    case INITIAL = 'INITIAL';
    case SALE = 'SALE';
    case VOID_RESTOCK = 'VOID_RESTOCK';
    case PURCHASE = 'PURCHASE';
    case MANUAL_OUT = 'MANUAL_OUT';
    case ADJUSTMENT = 'ADJUSTMENT';

    public function label(): string
    {
        return match ($this) {
            self::INITIAL => 'Stock inicial',
            self::SALE => 'Venta',
            self::VOID_RESTOCK => 'Anulación',
            self::PURCHASE => 'Entrada / Compra',
            self::MANUAL_OUT => 'Salida / Merma',
            self::ADJUSTMENT => 'Ajuste de conteo',
        };
    }
}
