<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Validation;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class InputValidator
{
    /**
     * @param array<string, mixed> $data
     */
    public static function requireString(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidValueException(sprintf('El campo "%s" es obligatorio y debe ser texto no vacio.', $field));
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function optionalString(array $data, string $field): ?string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }

        if (!is_string($data[$field])) {
            throw new InvalidValueException(sprintf('El campo "%s" debe ser texto.', $field));
        }

        $trimmed = trim($data[$field]);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function requireInt(array $data, string $field): int
    {
        $value = $data[$field] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidValueException(sprintf('El campo "%s" es obligatorio y debe ser un numero entero.', $field));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function optionalInt(array $data, string $field): ?int
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }

        return self::requireInt($data, $field);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function optionalBool(array $data, string $field, ?bool $default = null): ?bool
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $default;
        }

        if (is_bool($data[$field])) {
            return $data[$field];
        }

        throw new InvalidValueException(sprintf('El campo "%s" debe ser booleano.', $field));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    public static function requireListOfObjects(array $data, string $field): array
    {
        $value = $data[$field] ?? null;

        if (!is_array($value) || $value === []) {
            throw new InvalidValueException(sprintf('El campo "%s" es obligatorio y debe ser una lista no vacia.', $field));
        }

        $list = [];

        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new InvalidValueException(sprintf('Cada elemento en "%s" debe ser un objeto JSON.', $field));
            }

            $assoc = [];

            foreach ($item as $k => $v) {
                if (is_string($k)) {
                    $assoc[$k] = $v;
                }
            }

            $list[] = $assoc;
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    public static function optionalListOfObjects(array $data, string $field): array
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return [];
        }

        $value = $data[$field];

        if (!is_array($value)) {
            throw new InvalidValueException(sprintf('El campo "%s" debe ser una lista.', $field));
        }

        $list = [];

        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new InvalidValueException(sprintf('Cada elemento en "%s" debe ser un objeto JSON.', $field));
            }

            $assoc = [];

            foreach ($item as $k => $v) {
                if (is_string($k)) {
                    $assoc[$k] = $v;
                }
            }

            $list[] = $assoc;
        }

        return $list;
    }
}
