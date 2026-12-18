<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Exception;

final class TenantIsolationViolationException extends DomainException
{
    public function __construct(string $message = 'Operacion denegada por violacion de aislamiento multitenant.')
    {
        parent::__construct($message, 'TENANT_ISOLATION_VIOLATION');
    }
}
