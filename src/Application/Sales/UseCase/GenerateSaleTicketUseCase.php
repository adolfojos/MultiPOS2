<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\UseCase;

use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Sales\Contract\TicketRendererInterface;
use MultiPOS\Domain\Sales\ValueObject\RenderedTicket;
use MultiPOS\Domain\Sales\ValueObject\TicketFormat;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;

final readonly class GenerateSaleTicketUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private SaleRepositoryInterface $saleRepository,
        private CustomerRepositoryInterface $customerRepository,
        private TicketRendererInterface $ticketRenderer,
    ) {}

    public function execute(TenantId $tenantId, Uuid $saleId, TicketFormat $format = TicketFormat::HTML): RenderedTicket
    {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $sale = $this->saleRepository->findById($tenantId, $saleId);

        if ($sale === null) {
            throw new EntityNotFoundException('Sale', $saleId->value);
        }

        $customer = $sale->customerId() !== null
            ? $this->customerRepository->findById($tenantId, $sale->customerId())
            : null;

        return $this->ticketRenderer->render($tenant, $sale, $customer, $format);
    }
}
