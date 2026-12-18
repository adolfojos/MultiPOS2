<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\ValueObject;

enum ExportReportType: string
{
    case SALES = 'sales';
    case CASH_FLOW = 'cash-flow';
    case INVENTORY_VALUATION = 'inventory-valuation';
    case RECEIVABLES = 'receivables';
}
