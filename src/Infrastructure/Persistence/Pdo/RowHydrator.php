<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo;

use DateTimeImmutable;
use PDO;
use PDOStatement;
use RuntimeException;

final readonly class RowHydrator
{
    public static function prepare(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->prepare($sql);

        if ($statement === false) {
            throw new RuntimeException('No se pudo preparar la consulta SQL en PDO.');
        }

        return $statement;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        if (!is_string($value)) {
            throw new RuntimeException(sprintf('Columna "%s" esperada como string.', $column));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableString(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new RuntimeException(sprintf('Columna "%s" esperada como string o null.', $column));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new RuntimeException(sprintf('Columna "%s" esperada como entero.', $column));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function bool(array $row, string $column): bool
    {
        return self::int($row, $column) === 1;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function dateTime(array $row, string $column): DateTimeImmutable
    {
        return new DateTimeImmutable(self::string($row, $column));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableDateTime(array $row, string $column): ?DateTimeImmutable
    {
        $value = self::nullableString($row, $column);

        return $value !== null ? new DateTimeImmutable($value) : null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function jsonArray(array $row, string $column): array
    {
        $decoded = json_decode(self::string($row, $column), true);

        if (!is_array($decoded)) {
            return [];
        }

        $result = [];

        foreach ($decoded as $key => $val) {
            if (is_string($key)) {
                $result[$key] = $val;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<array<string, mixed>>
     */
    public static function jsonList(array $row, string $column): array
    {
        $decoded = json_decode(self::string($row, $column), true);

        if (!is_array($decoded)) {
            return [];
        }

        $list = [];

        foreach ($decoded as $item) {
            if (is_array($item)) {
                $assoc = [];

                foreach ($item as $key => $val) {
                    if (is_string($key)) {
                        $assoc[$key] = $val;
                    }
                }

                $list[] = $assoc;
            }
        }

        return $list;
    }
}
