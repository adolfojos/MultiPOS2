<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\Contract;

use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Sales\ValueObject\RenderedTicket;
use MultiPOS\Domain\Sales\ValueObject\TicketFormat;
use MultiPOS\Domain\Tenancy\Entity\Tenant;

interface TicketRendererInterface
{
    public function render(
        Tenant $tenant,
        Sale $sale,
        ?Customer $customer,
        TicketFormat $format,
    ): RenderedTicket;
}
