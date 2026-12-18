<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\Contract;

use MultiPOS\Domain\Analytics\ValueObject\ExportedReport;

interface ReportExporterInterface
{
    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function exportCsv(string $reportName, array $headers, array $rows): ExportedReport;
}
