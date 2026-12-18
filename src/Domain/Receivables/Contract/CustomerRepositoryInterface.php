<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\Contract;

use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Shared\ValueObject\DocumentId;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

interface CustomerRepositoryInterface
{
    public function findById(TenantId $tenantId, Uuid $customerId): ?Customer;

    public function findByDocumentId(TenantId $tenantId, DocumentId $documentId): ?Customer;

    /**
     * @return list<Customer>
     */
    public function findAllByTenant(
        TenantId $tenantId,
        ?string $search = null,
        int $limit = 100,
        int $offset = 0,
        bool $includeInactive = false,
    ): array;

    public function save(Customer $customer): void;
}
