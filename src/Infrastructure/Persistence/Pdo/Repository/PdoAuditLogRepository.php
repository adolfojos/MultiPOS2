<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoAuditLogRepository implements AuditLogRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function append(AuditLog $log): void
    {
        $sql = <<<'SQL'
            INSERT INTO audit_logs (id, tenant_id, actor_user_id, action, entity_type, entity_id, metadata_json, occurred_at)
            VALUES (:id, :tenant_id, :actor_user_id, :action, :entity_type, :entity_id, :metadata_json, :occurred_at)
        SQL;

        RowHydrator::prepare($this->pdo, $sql)->execute([
            'id' => $log->id->value,
            'tenant_id' => $log->tenantId?->value(),
            'actor_user_id' => $log->actorUserId->value,
            'action' => $log->action,
            'entity_type' => $log->entityType,
            'entity_id' => $log->entityId,
            'metadata_json' => (string) json_encode($log->metadata),
            'occurred_at' => $log->occurredAt->format(DateTimeInterface::ATOM),
        ]);
    }

    public function findByTenant(TenantId $tenantId, int $limit = 100, int $offset = 0): array
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM audit_logs WHERE tenant_id = :tenant_id ORDER BY occurred_at DESC LIMIT :limit OFFSET :offset',
        );
        $stmt->bindValue(':tenant_id', $tenantId->value());
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $logs = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $logs[] = $this->hydrate($row);
        }

        return $logs;
    }

    public function findGlobal(int $limit = 100, int $offset = 0): array
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM audit_logs ORDER BY occurred_at DESC LIMIT :limit OFFSET :offset',
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $logs = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $logs[] = $this->hydrate($row);
        }

        return $logs;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): AuditLog
    {
        $rawMeta = RowHydrator::jsonArray($row, 'metadata_json');
        /** @var array<string, scalar|null> $cleanMeta */
        $cleanMeta = [];

        foreach ($rawMeta as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $cleanMeta[$k] = $v;
            }
        }

        $tenantRaw = RowHydrator::nullableString($row, 'tenant_id');

        return new AuditLog(
            id: Uuid::fromString(RowHydrator::string($row, 'id')),
            tenantId: $tenantRaw !== null ? TenantId::fromString($tenantRaw) : null,
            actorUserId: Uuid::fromString(RowHydrator::string($row, 'actor_user_id')),
            action: RowHydrator::string($row, 'action'),
            entityType: RowHydrator::string($row, 'entity_type'),
            entityId: RowHydrator::nullableString($row, 'entity_id'),
            metadata: $cleanMeta,
            occurredAt: RowHydrator::dateTime($row, 'occurred_at'),
        );
    }
}
