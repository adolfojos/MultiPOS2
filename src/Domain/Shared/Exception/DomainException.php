<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Exception;

use RuntimeException;

class DomainException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'DOMAIN_ERROR',
    ) {
        parent::__construct($message);
    }
}
