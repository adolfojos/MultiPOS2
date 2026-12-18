<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\Contract;

interface SpreadsheetWriterInterface
{
    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function writeXlsx(string $sheetName, array $headers, array $rows): string;

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function writeCsv(array $headers, array $rows): string;
}
