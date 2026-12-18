<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use MultiPOS\Application\Receivables\DTO\SaveCustomerInput;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class SaveCustomerUseCase
{
    public function __construct(
        private CustomerRepositoryInterface $customerRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, SaveCustomerInput $input, ?Uuid $existingCustomerId = null): Customer
    {
        $duplicate = $this->customerRepository->findByDocumentId($tenantId, $input->documentId);

        if ($existingCustomerId !== null) {
            $customer = $this->customerRepository->findById($tenantId, $existingCustomerId);

            if ($customer === null) {
                throw new EntityNotFoundException('Customer', $existingCustomerId->value);
            }

            if ($duplicate !== null && !$duplicate->id()->equals($existingCustomerId)) {
                throw new InvalidValueException(
                    sprintf('Ya existe otro contacto con el documento %s en este comercio.', $input->documentId->value),
                );
            }

            $customer->updateProfile(
                fullName: $input->fullName,
                documentId: $input->documentId,
                whatsappPhone: $input->whatsappPhone,
                email: $input->email,
                creditLimitUsd: $input->creditLimitUsd,
            );
            $this->customerRepository->save($customer);

            return $customer;
        }

        if ($duplicate !== null) {
            if (!$duplicate->isActive()) {
                $duplicate->activate();
                $duplicate->updateProfile(
                    fullName: $input->fullName,
                    documentId: $input->documentId,
                    whatsappPhone: $input->whatsappPhone,
                    email: $input->email,
                    creditLimitUsd: $input->creditLimitUsd,
                );
                $this->customerRepository->save($duplicate);

                return $duplicate;
            }

            throw new InvalidValueException(
                sprintf('Ya existe un contacto registrado con el documento %s.', $input->documentId->value),
            );
        }

        $customer = new Customer(
            id: $this->uuidGenerator->generate(),
            tenantId: $tenantId,
            fullName: $input->fullName,
            documentId: $input->documentId,
            whatsappPhone: $input->whatsappPhone,
            email: $input->email,
            createdAt: $this->clock->now(),
            creditLimitUsd: $input->creditLimitUsd,
            active: true,
        );

        $this->customerRepository->save($customer);

        return $customer;
    }
}
