<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Exception;

final class InvalidValueException extends DomainException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 'INVALID_VALUE');
    }
}
