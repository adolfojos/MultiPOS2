<?php

declare(strict_types=1);

namespace MultiPOS\Application\Import\Contract;

interface SpreadsheetReaderInterface
{
    /**
     * Lee un archivo .xlsx o .csv y devuelve filas indexadas secuencialmente (fila 0 = cabecera).
     *
     * @return list<list<string>>
     */
    public function read(string $filename, string $binaryContent): array;
}
