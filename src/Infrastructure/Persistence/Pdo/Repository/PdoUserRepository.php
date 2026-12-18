<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(Uuid $userId): ?User
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId->value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByEmail(Email $email): ?User
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email->value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByTenant(TenantId $tenantId): array
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM users WHERE tenant_id = :tenant_id ORDER BY created_at DESC');
        $stmt->execute(['tenant_id' => $tenantId->value()]);

        $users = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $users[] = $this->hydrate($row);
        }

        return $users;
    }

    public function findAll(): array
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM users ORDER BY created_at DESC');
        $stmt->execute();

        $users = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $users[] = $this->hydrate($row);
        }

        return $users;
    }

    public function hasOperationalHistory(Uuid $userId): bool
    {
        $salesStmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT 1 FROM sales WHERE seller_user_id = :uid1 OR voided_by_user_id = :uid2 LIMIT 1',
        );
        $salesStmt->execute([
            'uid1' => $userId->value,
            'uid2' => $userId->value,
        ]);

        if ($salesStmt->fetchColumn() !== false) {
            return true;
        }

        $queries = [
            'SELECT 1 FROM stock_movements WHERE performed_by_user_id = :uid LIMIT 1',
            'SELECT 1 FROM credit_payments WHERE recorded_by_user_id = :uid LIMIT 1',
            'SELECT 1 FROM exchange_rates WHERE created_by_user_id = :uid LIMIT 1',
            'SELECT 1 FROM audit_logs WHERE actor_user_id = :uid LIMIT 1',
        ];

        foreach ($queries as $sql) {
            $stmt = RowHydrator::prepare($this->pdo, $sql);
            $stmt->execute(['uid' => $userId->value]);

            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }

        return false;
    }

    public function save(User $user): void
    {
        $existing = $this->findById($user->id());

        $params = [
            'id' => $user->id()->value,
            'tenant_id' => $user->tenantId()?->value(),
            'full_name' => $user->fullName(),
            'email' => $user->email()->value,
            'password_hash' => $user->passwordHash(),
            'role' => $user->role()->value,
            'is_active' => $user->isActive() ? 1 : 0,
            'created_at' => $user->createdAt()->format(DateTimeInterface::ATOM),
            'last_login_at' => $user->lastLoginAt()?->format(DateTimeInterface::ATOM),
        ];

        if ($existing === null) {
            $sql = <<<'SQL'
                INSERT INTO users (id, tenant_id, full_name, email, password_hash, role, is_active, created_at, last_login_at)
                VALUES (:id, :tenant_id, :full_name, :email, :password_hash, :role, :is_active, :created_at, :last_login_at)
            SQL;
            RowHydrator::prepare($this->pdo, $sql)->execute($params);

            return;
        }

        unset($params['created_at']);

        $sql = <<<'SQL'
            UPDATE users SET
                tenant_id = :tenant_id,
                full_name = :full_name,
                email = :email,
                password_hash = :password_hash,
                role = :role,
                is_active = :is_active,
                last_login_at = :last_login_at
            WHERE id = :id
        SQL;
        RowHydrator::prepare($this->pdo, $sql)->execute($params);
    }

    public function delete(Uuid $userId): void
    {
        $stmt = RowHydrator::prepare($this->pdo, 'DELETE FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId->value]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): User
    {
        $tenantIdRaw = RowHydrator::nullableString($row, 'tenant_id');
        $lastLoginRaw = RowHydrator::nullableString($row, 'last_login_at');

        return new User(
            id: Uuid::fromString(RowHydrator::string($row, 'id')),
            tenantId: $tenantIdRaw !== null ? TenantId::fromString($tenantIdRaw) : null,
            fullName: RowHydrator::string($row, 'full_name'),
            email: Email::fromString(RowHydrator::string($row, 'email')),
            passwordHash: RowHydrator::string($row, 'password_hash'),
            role: UserRole::from(RowHydrator::string($row, 'role')),
            active: RowHydrator::bool($row, 'is_active'),
            createdAt: RowHydrator::dateTime($row, 'created_at'),
            lastLoginAt: $lastLoginRaw !== null ? RowHydrator::dateTime($row, 'last_login_at') : null,
        );
    }
}
