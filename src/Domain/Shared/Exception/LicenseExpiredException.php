<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Exception;

final class LicenseExpiredException extends DomainException
{
    public function __construct(string $message = 'La licencia comercial del comercio se encuentra vencida o revocada.')
    {
        parent::__construct($message, 'LICENSE_EXPIRED');
    }
}
