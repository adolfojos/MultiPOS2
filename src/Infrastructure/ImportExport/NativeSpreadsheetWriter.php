<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\ImportExport;

use MultiPOS\Application\Import\Contract\SpreadsheetWriterInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use ZipArchive;

final readonly class NativeSpreadsheetWriter implements SpreadsheetWriterInterface
{
    public function writeCsv(array $headers, array $rows): string
    {
        $lines = [$this->formatCsvRow($headers)];

        foreach ($rows as $row) {
            $lines[] = $this->formatCsvRow($row);
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    public function writeXlsx(string $sheetName, array $headers, array $rows): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'mpos_out_xlsx_');

        if ($tmpFile === false) {
            throw new InvalidValueException('No se pudo crear archivo temporal para generar el Excel (.xlsx).');
        }

        try {
            $zip = new ZipArchive();

            if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new InvalidValueException('No se pudo inicializar el paquete Excel (.xlsx).');
            }

            $safeSheetName = self::escapeXml(mb_substr(preg_replace('/[:\\\\\/?*\[\]]/', ' ', $sheetName) ?? 'Datos', 0, 31));

            $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
            $zip->addFromString('_rels/.rels', $this->rootRelsXml());
            $zip->addFromString('xl/workbook.xml', $this->workbookXml($safeSheetName));
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
            $zip->addFromString('xl/styles.xml', $this->stylesXml());
            $zip->addFromString('xl/worksheets/sheet1.xml', $this->worksheetXml($headers, $rows));
            $zip->close();

            $binary = file_get_contents($tmpFile);

            if (!is_string($binary)) {
                throw new InvalidValueException('No se pudo leer el archivo Excel generado.');
            }

            return $binary;
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * @param list<string> $cells
     */
    private function formatCsvRow(array $cells): string
    {
        $escaped = [];

        foreach ($cells as $cell) {
            $safe = $cell;

            if ($safe !== '' && in_array($safe[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $safe = "'" . $safe;
            }

            if (str_contains($safe, ',') || str_contains($safe, '"') || str_contains($safe, "\n") || str_contains($safe, "\r")) {
                $safe = '"' . str_replace('"', '""', $safe) . '"';
            }

            $escaped[] = $safe;
        }

        return implode(',', $escaped);
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    private function worksheetXml(array $headers, array $rows): string
    {
        $colCount = count($headers);
        $colsXml = '<cols>';

        for ($i = 0; $i < $colCount; ++$i) {
            $colNum = $i + 1;
            $width = max(14, min(38, mb_strlen($headers[$i]) + 8));
            $colsXml .= sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>', $colNum, $colNum, $width);
        }

        $colsXml .= '</cols>';

        $sheetData = '<sheetData>';
        $sheetData .= $this->buildRowXml(1, $headers, true);

        foreach ($rows as $idx => $row) {
            $sheetData .= $this->buildRowXml($idx + 2, $row, false);
        }

        $sheetData .= '</sheetData>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml
            . $sheetData
            . '</worksheet>';
    }

    /**
     * @param list<string> $cells
     */
    private function buildRowXml(int $rowNumber, array $cells, bool $isHeader): string
    {
        $xml = sprintf('<row r="%d">', $rowNumber);
        $styleAttr = $isHeader ? ' s="1"' : '';

        foreach ($cells as $colIndex => $value) {
            $colLetter = self::indexToColumnLetter($colIndex);
            $ref = $colLetter . $rowNumber;
            $escaped = self::escapeXml($value);
            $xml .= sprintf(
                '<c r="%s" t="inlineStr"%s><is><t xml:space="preserve">%s</t></is></c>',
                $ref,
                $styleAttr,
                $escaped,
            );
        }

        $xml .= '</row>';

        return $xml;
    }

    private function contentTypesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>
XML;
    }

    private function rootRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML;
    }

    private function workbookXml(string $safeSheetName): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $safeSheetName . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private function workbookRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>
XML;
    }

    private function stylesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="2">
    <font><sz val="11"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
  </fonts>
  <fills count="3">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF00A884"/><bgColor indexed="64"/></patternFill></fill>
  </fills>
  <borders count="1">
    <border><left/><right/><top/><bottom/><diagonal/></border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="2">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
  </cellXfs>
</styleSheet>
XML;
    }

    private static function indexToColumnLetter(int $index): string
    {
        $letter = '';
        $num = $index + 1;

        while ($num > 0) {
            $rem = ($num - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $num = intdiv($num - 1, 26);
        }

        return $letter;
    }

    private static function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
