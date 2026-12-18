<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\Contract;

use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

interface CreditAccountRepositoryInterface
{
    public function findById(TenantId $tenantId, Uuid $creditAccountId): ?CreditAccount;

    public function findBySaleId(TenantId $tenantId, Uuid $saleId): ?CreditAccount;

    /**
     * @return list<CreditAccount>
     */
    public function findByTenant(
        TenantId $tenantId,
        ?CreditStatus $status = null,
        ?Uuid $customerId = null,
        int $limit = 100,
        int $offset = 0,
    ): array;

    public function save(CreditAccount $account): void;

    public function deleteBySaleId(TenantId $tenantId, Uuid $saleId): void;
}
