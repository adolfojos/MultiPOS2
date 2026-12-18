<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Shared\ValueObject\DocumentId;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoCustomerRepository implements CustomerRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(TenantId $tenantId, Uuid $customerId): ?Customer
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM customers WHERE tenant_id = :tenant_id AND id = :id LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'id' => $customerId->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByDocumentId(TenantId $tenantId, DocumentId $documentId): ?Customer
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM customers WHERE tenant_id = :tenant_id AND document_id = :document_id LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'document_id' => $documentId->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findAllByTenant(
        TenantId $tenantId,
        ?string $search = null,
        int $limit = 100,
        int $offset = 0,
        bool $includeInactive = false,
    ): array {
        $where = ['tenant_id = :tenant_id'];
        $params = ['tenant_id' => $tenantId->value()];

        if (!$includeInactive) {
            $where[] = 'is_active = 1';
        }

        if ($search !== null && trim($search) !== '') {
            $like = '%' . strtolower(trim($search)) . '%';
            $compact = '%' . strtolower((string) preg_replace('/[\s.\-]+/', '', trim($search))) . '%';
            $where[] = '(LOWER(full_name) LIKE :q1 OR LOWER(document_id) LIKE :q2 OR COALESCE(whatsapp_phone, \'\') LIKE :q3 OR REPLACE(LOWER(document_id), \'-\', \'\') LIKE :q4)';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $compact;
            $params['q4'] = $compact;
        }

        $sql = 'SELECT * FROM customers WHERE ' . implode(' AND ', $where) . ' ORDER BY full_name ASC LIMIT :limit OFFSET :offset';
        $stmt = RowHydrator::prepare($this->pdo, $sql);

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $customers = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $customers[] = $this->hydrate($row);
        }

        return $customers;
    }

    public function save(Customer $customer): void
    {
        $existing = $this->findById($customer->tenantId(), $customer->id());

        $params = [
            'id' => $customer->id()->value,
            'tenant_id' => $customer->tenantId()->value(),
            'full_name' => $customer->fullName(),
            'document_id' => $customer->documentId(),
            'whatsapp_phone' => $customer->whatsappPhone()?->e164,
            'email' => $customer->email()?->value,
            'credit_limit_usd_cents' => $customer->creditLimitUsd()?->amountCents,
            'is_active' => $customer->isActive() ? 1 : 0,
            'created_at' => $customer->createdAt()->format(DateTimeInterface::ATOM),
        ];

        if ($existing === null) {
            $sql = <<<'SQL'
                INSERT INTO customers (id, tenant_id, full_name, document_id, whatsapp_phone, email, credit_limit_usd_cents, is_active, created_at)
                VALUES (:id, :tenant_id, :full_name, :document_id, :whatsapp_phone, :email, :credit_limit_usd_cents, :is_active, :created_at)
            SQL;
            RowHydrator::prepare($this->pdo, $sql)->execute($params);

            return;
        }

        unset($params['created_at']);

        $sql = <<<'SQL'
            UPDATE customers SET
                full_name = :full_name,
                document_id = :document_id,
                whatsapp_phone = :whatsapp_phone,
                email = :email,
                credit_limit_usd_cents = :credit_limit_usd_cents,
                is_active = :is_active
            WHERE tenant_id = :tenant_id AND id = :id
        SQL;
        RowHydrator::prepare($this->pdo, $sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Customer
    {
        $emailRaw = RowHydrator::nullableString($row, 'email');
        $phoneRaw = RowHydrator::nullableString($row, 'whatsapp_phone');
        $limitRaw = $row['credit_limit_usd_cents'] ?? null;
        $creditLimit = (is_int($limitRaw) || (is_string($limitRaw) && is_numeric($limitRaw)))
            ? Money::usd((int) $limitRaw)
            : null;
        $activeRaw = $row['is_active'] ?? 1;
        $active = (int) (is_scalar($activeRaw) ? $activeRaw : 1) === 1;

        return new Customer(
            id: Uuid::fromString(RowHydrator::string($row, 'id')),
            tenantId: TenantId::fromString(RowHydrator::string($row, 'tenant_id')),
            fullName: RowHydrator::string($row, 'full_name'),
            documentId: RowHydrator::string($row, 'document_id'),
            whatsappPhone: $phoneRaw !== null && trim($phoneRaw) !== '' ? PhoneNumber::fromString($phoneRaw) : null,
            email: $emailRaw !== null ? Email::fromString($emailRaw) : null,
            createdAt: RowHydrator::dateTime($row, 'created_at'),
            creditLimitUsd: $creditLimit,
            active: $active,
        );
    }
}
