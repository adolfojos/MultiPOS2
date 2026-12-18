<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Exception;

final class EntityNotFoundException extends DomainException
{
    public function __construct(string $entityName, string $identifier)
    {
        parent::__construct(
            sprintf('%s con identificador "%s" no fue encontrado.', $entityName, $identifier),
            'ENTITY_NOT_FOUND',
        );
    }
}
