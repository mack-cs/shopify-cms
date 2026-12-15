<?php

namespace App\Services\ManualStock;

use League\Csv\Reader;
use RuntimeException;
use ZipArchive;

class TabularFile
{
    /**
     * @return list<list<string>>
     */
    public function rows(string $path, ?string $filename = null): array
    {
        $name = strtolower((string) ($filename ?: $path));
        if (str_ends_with($name, '.xls') && ! str_ends_with($name, '.xlsx')) {
            throw new RuntimeException('Save the Excel file as .xlsx or export it as CSV.');
        }
        if (str_ends_with($name, '.xlsx') || $this->isZip($path)) {
            return $this->xlsx($path);
        }

        return $this->csv($path);
    }

    /**
     * @return list<list<string>>
     */
    private function csv(string $path): array
    {
        $sample = (string) file_get_contents($path, false, null, 0, 4096);
        $sample = preg_replace('/^\xEF\xBB\xBF/', '', $sample) ?? $sample;
        $delimiter = substr_count($sample, ';') > substr_count($sample, ',') ? ';' : ',';
        $reader = Reader::createFromPath($path);
        $reader->setDelimiter($delimiter);
        $rows = [];
        foreach ($reader->getRecords() as $record) {
            $rows[] = array_map(fn ($value): string => trim((string) $value), array_values($record));
        }
        if (isset($rows[0][0])) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0]) ?? $rows[0][0];
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The Excel file could not be read.');
        }
        $shared = $this->sharedStrings($zip->getFromName('xl/sharedStrings.xml'));
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if (! is_string($sheetXml) || $sheetXml === '') {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = (string) $zip->getNameIndex($index);
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $entry) === 1) {
                    $sheetXml = $zip->getFromName($entry);
                    break;
                }
            }
        }
        $zip->close();
        if (! is_string($sheetXml) || $sheetXml === '') {
            throw new RuntimeException('The Excel file has no worksheet.');
        }
        $xml = simplexml_load_string($sheetXml);
        if ($xml === false) {
            throw new RuntimeException('The Excel worksheet could not be read.');
        }
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rows = [];
        foreach ($xml->children($ns)->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $cell) {
                $column = $this->columnIndex((string) $cell->attributes()['r']);
                $cells[$column] = $this->cellValue($cell, $shared);
            }
            if ($cells === []) {
                $rows[] = [];

                continue;
            }
            $values = [];
            for ($index = 0; $index <= max(array_keys($cells)); $index++) {
                $values[] = trim($cells[$index] ?? '');
            }
            $rows[] = $values;
        }

        return $rows;
    }

    private function isZip(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 2);
        fclose($handle);

        return $magic === 'PK';
    }

    /**
     * @return array<int, string>
     */
    private function sharedStrings(string|false $xml): array
    {
        if (! is_string($xml) || $xml === '') {
            return [];
        }
        $parsed = simplexml_load_string($xml);
        if ($parsed === false) {
            return [];
        }
        $strings = [];
        foreach ($parsed->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->si as $item) {
            $text = (string) ($item->t ?? '');
            foreach ($item->r as $run) {
                $text .= (string) ($run->t ?? '');
            }
            $strings[] = $text;
        }

        return $strings;
    }

    /**
     * @param  array<int, string>  $shared
     */
    private function cellValue(\SimpleXMLElement $cell, array $shared): string
    {
        $type = (string) $cell->attributes()['t'];
        if ($type === 'inlineStr') {
            return trim((string) ($cell->is->t ?? ''));
        }
        if (isset($cell->f) && ! isset($cell->v)) {
            return '';
        }
        $value = (string) ($cell->v ?? '');

        return $type === 's' ? ($shared[(int) $value] ?? '') : $value;
    }

    private function columnIndex(string $reference): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($reference)) ?? '';
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }
}
