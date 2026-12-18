<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import;

use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\Money;

final readonly class ImportValueParser
{
    public static function normalizeHeader(string $raw): string
    {
        $lower = mb_strtolower(trim($raw));
        $replacements = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ];
        $ascii = strtr($lower, $replacements);
        $clean = preg_replace('/[^a-z0-9]+/', '_', $ascii);

        return trim($clean ?? '', '_');
    }

    /**
     * Convierte "12,50", "12.50", "1.250,50", "1,250.50", "$12.50" a decimal canonico "12.50".
     */
    public static function parseMoneyUsd(string $raw): ?Money
    {
        $trimmed = trim(str_replace(['USD', 'usd', '$', ' '], '', $raw));

        if ($trimmed === '') {
            return null;
        }

        $hasComma = str_contains($trimmed, ',');
        $hasDot = str_contains($trimmed, '.');

        if ($hasComma && $hasDot) {
            $lastComma = strrpos($trimmed, ',');
            $lastDot = strrpos($trimmed, '.');

            if ($lastComma !== false && $lastDot !== false && $lastComma > $lastDot) {
                // Formato europeo/VE: 1.250,50
                $trimmed = str_replace('.', '', $trimmed);
                $trimmed = str_replace(',', '.', $trimmed);
            } else {
                // Formato US: 1,250.50
                $trimmed = str_replace(',', '', $trimmed);
            }
        } elseif ($hasComma) {
            $trimmed = str_replace(',', '.', $trimmed);
        }

        if (preg_match('/^\d+(\.\d{1,4})?$/', $trimmed) !== 1 || !is_numeric($trimmed)) {
            return null;
        }

        // Redondear/normalizar a 2 decimales via bcmath sin float
        $scaled = bcmul($trimmed, '100', 2);
        $cents = (int) bcadd($scaled, '0.5', 0);

        return new Money($cents, Currency::USD);
    }

    public static function parseNonNegativeInt(string $raw): ?int
    {
        $trimmed = trim(str_replace([' ', ',00', '.00'], '', $raw));

        if ($trimmed === '' || preg_match('/^\d+$/', $trimmed) !== 1) {
            return null;
        }

        return (int) $trimmed;
    }

    public static function parseUnit(string $raw): ?UnitOfMeasure
    {
        $norm = self::normalizeHeader($raw);

        if ($norm === '') {
            return UnitOfMeasure::UNIT;
        }

        return match ($norm) {
            'und', 'unid', 'unidad', 'unidades', 'unit', 'u', 'pza', 'pieza' => UnitOfMeasure::UNIT,
            'kg', 'kilo', 'kilos', 'kilogramo', 'kilogramos' => UnitOfMeasure::KG,
            'g', 'gr', 'grs', 'gramo', 'gramos', 'gram' => UnitOfMeasure::GRAM,
            'l', 'lt', 'lts', 'litro', 'litros', 'liter' => UnitOfMeasure::LITER,
            'ml', 'mililitro', 'mililitros' => UnitOfMeasure::ML,
            'paq', 'paquete', 'paquetes', 'pack', 'bulto' => UnitOfMeasure::PACK,
            'caja', 'cajas', 'box' => UnitOfMeasure::BOX,
            default => null,
        };
    }

    public static function parseVerificationStatus(string $raw): ?VerificationStatus
    {
        $norm = self::normalizeHeader($raw);

        if ($norm === '' || in_array($norm, ['verificado', 'verified', 'aprobado', 'activo'], true)) {
            return VerificationStatus::VERIFIED;
        }

        if (in_array($norm, ['pendiente', 'pending', 'por_revisar'], true)) {
            return VerificationStatus::PENDING;
        }

        return null;
    }

    public static function isExplicitInternalEanMarker(string $raw): bool
    {
        $norm = self::normalizeHeader($raw);

        return $norm === '' || in_array($norm, ['sin_ean', 'interno', 'sin_ean_interno', 'na', 'n_a', 'ninguno'], true);
    }
}
