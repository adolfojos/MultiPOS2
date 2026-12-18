<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Catalog\ValueObject;

enum UnitOfMeasure: string
{
    case UNIT = 'UNIT';
    case KG = 'KG';
    case GRAM = 'GRAM';
    case LITER = 'LITER';
    case ML = 'ML';
    case PACK = 'PACK';
    case BOX = 'BOX';

    public function shortLabel(): string
    {
        return match ($this) {
            self::UNIT => 'unidad',
            self::KG => 'kg',
            self::GRAM => 'g',
            self::LITER => 'L',
            self::ML => 'ml',
            self::PACK => 'paquete',
            self::BOX => 'caja',
        };
    }

    public function displayLabel(): string
    {
        return match ($this) {
            self::UNIT => 'Unidad',
            self::KG => 'Kilogramo (kg)',
            self::GRAM => 'Gramo (g)',
            self::LITER => 'Litro (L)',
            self::ML => 'Mililitro (ml)',
            self::PACK => 'Paquete',
            self::BOX => 'Caja',
        };
    }
}
