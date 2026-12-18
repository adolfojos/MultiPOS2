<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Exception;

final class AuthorizationException extends DomainException
{
    public function __construct(string $message = 'No tiene permisos para ejecutar esta operacion.')
    {
        parent::__construct($message, 'FORBIDDEN');
    }
}
