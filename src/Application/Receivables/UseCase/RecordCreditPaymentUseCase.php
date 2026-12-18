<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Receivables\DTO\RecordCreditPaymentInput;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\CreditPayment;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class RecordCreditPaymentUseCase
{
    public function __construct(
        private CreditAccountRepositoryInterface $creditRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private AuditLogRepositoryInterface $auditLogRepository,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        Uuid $creditAccountId,
        Uuid $actorUserId,
        RecordCreditPaymentInput $input,
    ): CreditAccount {
        return $this->tx->transactional(function () use ($tenantId, $creditAccountId, $actorUserId, $input): CreditAccount {
            $account = $this->creditRepository->findById($tenantId, $creditAccountId);

            if ($account === null) {
                throw new EntityNotFoundException('CreditAccount', $creditAccountId->value);
            }

            $now = $this->clock->now();
            $rate = $this->getRateUseCase->execute($tenantId)->rate;

            $payment = CreditPayment::create(
                id: $this->uuidGenerator->generate(),
                method: $input->method,
                amountPaid: $input->amountPaid,
                rate: $rate,
                recordedByUserId: $actorUserId,
                paidAt: $now,
                reference: $input->reference,
            );

            $account->registerPayment($payment);
            $this->creditRepository->save($account);

            $this->auditLogRepository->append(new AuditLog(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                actorUserId: $actorUserId,
                action: 'CREDIT_PAYMENT_RECORDED',
                entityType: 'CreditAccount',
                entityId: $account->id()->value,
                metadata: [
                    'method' => $input->method->value,
                    'applied_usd' => $payment->appliedUsd->toDecimalString(),
                    'remaining_usd' => $account->balanceUsd()->toDecimalString(),
                ],
                occurredAt: $now,
            ));

            return $account;
        });
    }
}
