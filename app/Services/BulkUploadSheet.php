<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

/** Reads the first worksheet as literal tabular input, without evaluating formulas. */
class BulkUploadSheet
{
    public const MAX_ROWS = 500;

    public function read(UploadedFile $file, array $columns): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $rows = match ($extension) {
            'csv' => $this->csv($file->getRealPath()),
            'xlsx' => $this->xlsx($file->getRealPath()),
            default => $this->fail('Choose an .xlsx or UTF-8 .csv file.'),
        };
        if (!$rows) $this->fail('The file is empty.');
        $header = array_shift($rows);
        $headers = array_map(fn ($value) => strtolower(trim(ltrim((string) $value, "\xEF\xBB\xBF"))), $header['cells']);
        while ($headers && end($headers) === '') array_pop($headers);
        if (!$headers || in_array('', $headers, true) || count(array_unique($headers)) !== count($headers)) {
            $this->fail('The first row must contain unique, non-empty column headers.');
        }
        $allowed = array_column($columns, 'name');
        $unknown = array_diff($headers, $allowed);
        if ($unknown) $this->fail('Unknown columns: '.implode(', ', $unknown).'. Download the template for this upload type.');
        $required = array_column(array_filter($columns, fn ($column) => $column['required']), 'name');
        if ($missing = array_diff($required, $headers)) $this->fail('Missing columns: '.implode(', ', $missing).'.');
        $records = [];
        foreach ($rows as $row) {
            if (count($row['cells']) > count($headers) && count(array_filter(array_slice($row['cells'], count($headers)), fn ($v) => trim((string) $v) !== ''))) {
                $this->fail("Row {$row['row']} has data without a column header.");
            }
            $cells = array_slice(array_pad($row['cells'], count($headers), ''), 0, count($headers));
            if (!count(array_filter($cells, fn ($value) => trim((string) $value) !== ''))) continue;
            $records[] = ['row' => $row['row'], 'data' => array_combine($headers, array_map(fn ($v) => trim((string) $v), $cells))];
            if (count($records) > self::MAX_ROWS) $this->fail('Upload at most '.self::MAX_ROWS.' data rows at a time.');
        }
        if (!$records) $this->fail('Add at least one data row below the headers.');
        return $records;
    }

    private function csv(string $path): array
    {
        $handle = fopen($path, 'r');
        $rows = [];
        try {
            while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $rows[] = ['row' => count($rows) + 1, 'cells' => $cells];
                if (count($rows) > 5000) $this->fail('The file contains too many rows. Remove unused rows.');
            }
        } finally {
            fclose($handle);
        }
        foreach ($rows as $row) foreach ($row['cells'] as $value) {
            if (!mb_check_encoding((string) $value, 'UTF-8')) $this->fail('Save CSV files using UTF-8 encoding.');
        }
        return $rows;
    }

    private function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) $this->fail('The Excel file cannot be opened. Save it as .xlsx and try again.');
        try {
            $expanded = 0;
            if ($zip->numFiles > 1000) $this->fail('The workbook is too complex. Copy the data into a clean template.');
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $expanded += $zip->statIndex($i)['size'];
                if ($expanded > 25 * 1024 * 1024) $this->fail('The expanded workbook exceeds 25 MB. Use a smaller file.');
            }
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $relations = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $sheet = ($workbook->xpath('/*[local-name()="workbook"]/*[local-name()="sheets"]/*[local-name()="sheet"]') ?: [])[0] ?? null;
            if (!$sheet) $this->fail('The workbook has no worksheets.');
            $relationship = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $target = null;
            foreach ($relations->xpath('/*/*[local-name()="Relationship"]') as $rel) {
                if ((string) $rel['Id'] === $relationship && (string) $rel['TargetMode'] !== 'External') $target = (string) $rel['Target'];
            }
            if (!$target || str_contains($target, '..')) $this->fail('The first worksheet has an invalid relationship.');
            $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->xpath('/*/*[local-name()="si"]') as $item) $strings[] = $this->text($item);
            }
            $rows = [];
            $lastRow = 0;
            foreach ($this->xml($zip, $sheetPath)->xpath('/*/*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                $number = (int) $row['r'] ?: $lastRow + 1;
                $lastRow = $number;
                $cells = [];
                foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
                    if ($cell->xpath('./*[local-name()="f"]')) $this->fail("Row {$number} contains a formula. Paste values only before uploading.");
                    $ref = (string) $cell['r'];
                    if (!preg_match('/^([A-Z]+)[0-9]+$/', $ref, $match)) $this->fail('Invalid Excel cell reference.');
                    $index = 0;
                    foreach (str_split($match[1]) as $letter) $index = $index * 26 + ord($letter) - 64;
                    if ($index > 100) $this->fail('The worksheet has too many columns. Use the supplied template.');
                    $value = (string) (($cell->xpath('./*[local-name()="v"]') ?: [])[0] ?? '');
                    $type = (string) $cell['t'];
                    if ($type === 's') {
                        if (!ctype_digit($value) || !array_key_exists((int) $value, $strings)) $this->fail("Row {$number} contains an invalid shared string.");
                        $value = $strings[(int) $value];
                    }
                    if ($type === 'inlineStr') $value = $this->text($cell);
                    if ($type === 'e') $this->fail("Row {$number} contains an Excel error.");
                    $cells[$index - 1] = $value;
                }
                if ($cells) {
                    $filled = array_fill(0, max(array_keys($cells)) + 1, '');
                    foreach ($cells as $index => $value) $filled[$index] = $value;
                    $rows[] = ['row' => $number, 'cells' => $filled];
                }
                if (count($rows) > 5000) $this->fail('The worksheet contains too many rows. Remove unused rows.');
            }
            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function text(SimpleXMLElement $node): string
    {
        return implode('', array_map('strval', $node->xpath('.//*[local-name()="t"]')));
    }

    private function xml(ZipArchive $zip, string $path): SimpleXMLElement
    {
        $content = $zip->getFromName($path);
        if ($content === false || stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) $this->fail('Invalid Excel XML content.');
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) $this->fail('The workbook contains unreadable XML.');
            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
