<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use Stringable;

final readonly class TenantId implements Stringable
{
    public Uuid $uuid;

    public function __construct(Uuid $uuid)
    {
        $this->uuid = $uuid;
    }

    public static function fromString(string $value): self
    {
        return new self(Uuid::fromString($value));
    }

    public function value(): string
    {
        return $this->uuid->value;
    }

    public function equals(self $other): bool
    {
        return $this->uuid->equals($other->uuid);
    }

    public function __toString(): string
    {
        return $this->uuid->value;
    }
}
