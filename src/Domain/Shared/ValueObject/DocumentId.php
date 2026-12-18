<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use Stringable;

final readonly class DocumentId implements Stringable
{
    public string $value;

    public function __construct(string $rawDocument)
    {
        $clean = strtoupper(str_replace([' ', '.'], '', trim($rawDocument)));

        if ($clean === '') {
            throw new InvalidValueException('El documento de identidad (cedula o RIF) no puede estar vacio.');
        }

        // RIF explicito con digito verificador (ej. J-40123456-7, V-18123456-0)
        if (preg_match('/^([VEJGPC])-?(\d{7,8})-(\d)$/', $clean, $matches) === 1) {
            $this->value = sprintf('%s-%s-%s', $matches[1], $matches[2], $matches[3]);

            return;
        }

        // RIF juridico/gubernamental sin guion final (ej. J401234567 -> J-40123456-7)
        if (preg_match('/^([JGC])-?(\d{8})(\d)$/', $clean, $matches) === 1) {
            $this->value = sprintf('%s-%s-%s', $matches[1], $matches[2], $matches[3]);

            return;
        }

        // Cedula o pasaporte venezolano (ej. V-18123456, E-82123456, P-12345678)
        if (preg_match('/^([VEP])-?(\d{5,9})$/', $clean, $matches) === 1) {
            $this->value = sprintf('%s-%s', $matches[1], $matches[2]);

            return;
        }

        throw new InvalidValueException(
            sprintf('Formato de cedula o RIF invalido (ej. V-18123456 o J-40123456-7): "%s".', $rawDocument),
        );
    }

    public static function fromString(string $rawDocument): self
    {
        return new self($rawDocument);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
