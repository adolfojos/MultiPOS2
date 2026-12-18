<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Export;

use MultiPOS\Domain\Analytics\Contract\ReportExporterInterface;
use MultiPOS\Domain\Analytics\ValueObject\ExportedReport;

final readonly class CsvReportExporter implements ReportExporterInterface
{
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    public function exportCsv(string $reportName, array $headers, array $rows): ExportedReport
    {
        $lines = [$this->formatRow($headers)];

        foreach ($rows as $row) {
            $lines[] = $this->formatRow($row);
        }

        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $reportName) ?? 'reporte';

        return new ExportedReport(
            content: self::UTF8_BOM . implode("\r\n", $lines) . "\r\n",
            contentType: 'text/csv; charset=utf-8',
            filename: sprintf('multipos2_%s.csv', $safeName),
        );
    }

    /**
     * @param list<string> $fields
     */
    private function formatRow(array $fields): string
    {
        return implode(',', array_map($this->escapeField(...), $fields));
    }

    private function escapeField(string $value): string
    {
        // Prevencion contra CSV formula injection al abrir en Excel
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            $value = "'" . $value;
        }

        if (strpbrk($value, ",\"\r\n") !== false) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }
}
