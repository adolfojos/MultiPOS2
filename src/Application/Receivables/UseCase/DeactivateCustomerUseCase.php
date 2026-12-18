<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class DeactivateCustomerUseCase
{
    public function __construct(
        private CustomerRepositoryInterface $customerRepository,
        private CreditAccountRepositoryInterface $creditRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $customerId, Uuid $actorUserId): void
    {
        $customer = $this->customerRepository->findById($tenantId, $customerId);

        if ($customer === null) {
            throw new EntityNotFoundException('Customer', $customerId->value);
        }

        $accounts = $this->creditRepository->findByTenant($tenantId, null, $customerId, 500, 0);

        foreach ($accounts as $account) {
            if ($account->balanceUsd()->isPositive()) {
                throw new DomainException(
                    'No se puede dar de baja a un cliente que mantiene saldo pendiente por cobrar.',
                    'CUSTOMER_HAS_OPEN_DEBT',
                );
            }
        }

        $customer->deactivate();
        $this->customerRepository->save($customer);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $tenantId,
            actorUserId: $actorUserId,
            action: 'CUSTOMER_DEACTIVATED',
            entityType: 'Customer',
            entityId: $customer->id()->value,
            metadata: [
                'full_name' => $customer->fullName(),
                'document_id' => $customer->documentId(),
            ],
            occurredAt: $this->clock->now(),
        ));
    }
}
