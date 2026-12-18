<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class AuditLog
{
    public string $action;

    public string $entityType;

    /**
     * @param array<string, scalar|null> $metadata
     */
    public function __construct(
        public Uuid $id,
        public ?TenantId $tenantId,
        public Uuid $actorUserId,
        string $action,
        string $entityType,
        public ?string $entityId,
        public array $metadata,
        public DateTimeImmutable $occurredAt,
    ) {
        $trimmedAction = trim($action);
        $trimmedType = trim($entityType);

        if ($trimmedAction === '' || $trimmedType === '') {
            throw new InvalidValueException('El registro de auditoria requiere accion y tipo de entidad.');
        }

        $this->action = $trimmedAction;
        $this->entityType = $trimmedType;
    }
}
