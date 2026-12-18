<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\ImportExport;

use MultiPOS\Application\Import\Contract\SpreadsheetReaderInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use SimpleXMLElement;
use ZipArchive;

final readonly class NativeSpreadsheetReader implements SpreadsheetReaderInterface
{
    private const int MAX_BYTES = 5 * 1024 * 1024;

    public function read(string $filename, string $binaryContent): array
    {
        if ($binaryContent === '') {
            throw new InvalidValueException('El archivo cargado esta vacio.');
        }

        if (strlen($binaryContent) > self::MAX_BYTES) {
            throw new InvalidValueException('El archivo supera el limite maximo permitido de 5 MB.');
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return match ($ext) {
            'xlsx' => $this->readXlsx($binaryContent),
            'csv' => $this->readCsv($binaryContent),
            default => throw new InvalidValueException('Formato no soportado. Use un archivo Excel (.xlsx) o CSV (.csv).'),
        };
    }

    /**
     * @return list<list<string>>
     */
    private function readCsv(string $binaryContent): array
    {
        // Eliminar BOM UTF-8 si existe
        if (str_starts_with($binaryContent, "\xEF\xBB\xBF")) {
            $binaryContent = substr($binaryContent, 3);
        }

        if (!mb_check_encoding($binaryContent, 'UTF-8')) {
            $converted = mb_convert_encoding($binaryContent, 'UTF-8', 'Windows-1252,ISO-8859-1');

            if (is_string($converted)) {
                $binaryContent = $converted;
            }
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $binaryContent);
        $firstLine = strtok($normalized, "\n");
        $delimiter = is_string($firstLine) && substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new InvalidValueException('No se pudo abrir el buffer temporal para leer el archivo CSV.');
        }

        fwrite($stream, $normalized);
        rewind($stream);

        $rows = [];

        while (($cols = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $cleanRow = [];
            $hasValue = false;

            foreach ($cols as $col) {
                $str = trim((string) ($col ?? ''));
                $cleanRow[] = $str;

                if ($str !== '') {
                    $hasValue = true;
                }
            }

            if ($hasValue) {
                $rows[] = $cleanRow;
            }
        }

        fclose($stream);

        if ($rows === []) {
            throw new InvalidValueException('El archivo CSV no contiene filas con datos.');
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function readXlsx(string $binaryContent): array
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'mpos_xlsx_');

        if ($tmpFile === false) {
            throw new InvalidValueException('No se pudo crear archivo temporal para procesar el Excel (.xlsx).');
        }

        try {
            if (file_put_contents($tmpFile, $binaryContent) === false) {
                throw new InvalidValueException('No se pudo escribir el archivo Excel temporal.');
            }

            $zip = new ZipArchive();

            if ($zip->open($tmpFile) !== true) {
                throw new InvalidValueException('El archivo .xlsx esta danado o no es un libro Excel valido.');
            }

            try {
                $sharedStrings = $this->parseSharedStrings($zip);
                $sheetXml = $this->locateFirstWorksheetXml($zip);
            } finally {
                $zip->close();
            }

            if ($sheetXml === null) {
                throw new InvalidValueException('El archivo Excel no contiene ninguna hoja de datos legible.');
            }

            return $this->parseWorksheet($sheetXml, $sharedStrings);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function parseSharedStrings(ZipArchive $zip): array
    {
        $xmlRaw = $zip->getFromName('xl/sharedStrings.xml');

        if (!is_string($xmlRaw) || $xmlRaw === '') {
            return [];
        }

        $xml = @simplexml_load_string($xmlRaw);

        if (!$xml instanceof SimpleXMLElement) {
            return [];
        }

        $strings = [];
        $siNodes = $xml->children();

        if (!$siNodes instanceof SimpleXMLElement) {
            return [];
        }

        foreach ($siNodes as $si) {
            if ($si->getName() !== 'si') {
                continue;
            }

            $text = '';

            if (isset($si->t)) {
                $text = (string) $si->t;
            } else {
                $runs = $si->children();

                if ($runs instanceof SimpleXMLElement) {
                    foreach ($runs as $run) {
                        if ($run->getName() === 'r' && isset($run->t)) {
                            $text .= (string) $run->t;
                        }
                    }
                }
            }

            $strings[] = trim($text);
        }

        return $strings;
    }

    private function locateFirstWorksheetXml(ZipArchive $zip): ?string
    {
        $candidates = [
            'xl/worksheets/sheet1.xml',
            'xl/worksheets/sheet0.xml',
        ];

        foreach ($candidates as $path) {
            $content = $zip->getFromName($path);

            if (is_string($content) && $content !== '') {
                return $content;
            }
        }

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);

            if (is_string($name) && str_starts_with($name, 'xl/worksheets/sheet') && str_ends_with($name, '.xml')) {
                $content = $zip->getFromIndex($i);

                if (is_string($content) && $content !== '') {
                    return $content;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $sharedStrings
     * @return list<list<string>>
     */
    private function parseWorksheet(string $sheetXmlRaw, array $sharedStrings): array
    {
        $xml = @simplexml_load_string($sheetXmlRaw);

        if (!$xml instanceof SimpleXMLElement || !isset($xml->sheetData)) {
            throw new InvalidValueException('No se pudo interpretar la estructura XML de la hoja Excel.');
        }

        $rows = [];
        $rowNodes = $xml->sheetData->row;

        if (!$rowNodes instanceof SimpleXMLElement) {
            throw new InvalidValueException('La hoja de Excel no contiene filas con datos.');
        }

        foreach ($rowNodes as $rowNode) {
            /** @var array<int, string> $indexedCells */
            $indexedCells = [];
            $maxCol = -1;
            $fallbackIndex = 0;

            $cellNodes = $rowNode->c;

            if (!$cellNodes instanceof SimpleXMLElement) {
                continue;
            }

            foreach ($cellNodes as $cellNode) {
                $attrs = $cellNode->attributes();
                $ref = $attrs !== null && isset($attrs['r']) ? (string) $attrs['r'] : '';
                $type = $attrs !== null && isset($attrs['t']) ? (string) $attrs['t'] : '';

                $colIndex = $ref !== '' ? self::columnRefToIndex($ref) : $fallbackIndex;
                $fallbackIndex = $colIndex + 1;

                if ($colIndex > $maxCol) {
                    $maxCol = $colIndex;
                }

                $value = $this->extractCellValue($cellNode, $type, $sharedStrings);
                $indexedCells[$colIndex] = trim($value);
            }

            if ($maxCol < 0) {
                continue;
            }

            $flatRow = [];
            $hasValue = false;

            for ($i = 0; $i <= $maxCol; ++$i) {
                $val = $indexedCells[$i] ?? '';
                $flatRow[] = $val;

                if ($val !== '') {
                    $hasValue = true;
                }
            }

            if ($hasValue) {
                $rows[] = $flatRow;
            }
        }

        if ($rows === []) {
            throw new InvalidValueException('La hoja de Excel no contiene filas con datos.');
        }

        return $rows;
    }

    /**
     * @param list<string> $sharedStrings
     */
    private function extractCellValue(SimpleXMLElement $cellNode, string $type, array $sharedStrings): string
    {
        if ($type === 's') {
            $idx = (int) ((string) ($cellNode->v ?? '-1'));

            return $sharedStrings[$idx] ?? '';
        }

        if ($type === 'inlineStr') {
            if (isset($cellNode->is->t)) {
                return (string) $cellNode->is->t;
            }

            if (isset($cellNode->is)) {
                $buf = '';
                $children = $cellNode->is->children();

                if ($children instanceof SimpleXMLElement) {
                    foreach ($children as $child) {
                        if ($child->getName() === 'r' && isset($child->t)) {
                            $buf .= (string) $child->t;
                        }
                    }
                }

                return $buf;
            }

            return '';
        }

        if ($type === 'b') {
            return ((string) ($cellNode->v ?? '0')) === '1' ? 'true' : 'false';
        }

        return (string) ($cellNode->v ?? '');
    }

    private static function columnRefToIndex(string $cellRef): int
    {
        $letters = preg_replace('/[^A-Za-z]/', '', $cellRef);

        if ($letters === null || $letters === '') {
            return 0;
        }

        $letters = strtoupper($letters);
        $index = 0;
        $len = strlen($letters);

        for ($i = 0; $i < $len; ++$i) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }
}
