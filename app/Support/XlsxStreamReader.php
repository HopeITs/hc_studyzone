<?php

declare(strict_types=1);

namespace App\Support;

use Generator;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Reads big .xlsx files row by row straight from the zipped XML, without
 * building a PhpSpreadsheet object (a 166k-row legacy table would need
 * gigabytes that way). Values come back raw: numbers as int/float (dates
 * stay Excel serial numbers), booleans as bool, text as string.
 */
final class XlsxStreamReader
{
    /** @var array<string, string> sheet name => path inside the zip */
    private array $sheets = [];

    /** @var list<string>|null */
    private ?array $sharedStrings = null;

    public function __construct(private readonly string $path)
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException('الملف ليس ملف Excel (.xlsx) صالحاً.');
        }

        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        $zip->close();

        if ($workbook === false || $rels === false) {
            throw new RuntimeException('الملف ليس ملف Excel (.xlsx) صالحاً.');
        }

        $targets = [];

        foreach ($this->elements($rels, 'Relationship') as $attributes) {
            $target = ltrim($attributes['Target'] ?? '', '/');
            $targets[$attributes['Id'] ?? ''] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
        }

        foreach ($this->elements($workbook, 'sheet') as $attributes) {
            $relationId = $attributes['r:id'] ?? '';

            if (isset($targets[$relationId])) {
                $this->sheets[$attributes['name'] ?? ''] = $targets[$relationId];
            }
        }
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return array_keys($this->sheets);
    }

    public function hasSheet(string $name): bool
    {
        return isset($this->sheets[$name]);
    }

    public function firstSheet(): ?string
    {
        return array_key_first($this->sheets);
    }

    /**
     * Rows below the header row as header => value, keyed by the Excel row
     * number. Rows above the header row (a legend) are ignored.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(string $sheet, int $headerRow = 1): Generator
    {
        $headers = null;

        foreach ($this->rawRows($sheet) as $rowNumber => $values) {
            if ($rowNumber < $headerRow) {
                continue;
            }

            if ($headers === null) {
                $headers = array_map(fn ($value) => trim((string) $value), $values);

                continue;
            }

            $row = [];

            foreach ($headers as $index => $header) {
                $row[$header] = $values[$index] ?? null;
            }

            yield $rowNumber => $row;
        }
    }

    /**
     * The header row's values in column order (empty when the sheet has none).
     *
     * @return list<string>
     */
    public function headers(string $sheet, int $headerRow = 1): array
    {
        foreach ($this->rawRows($sheet) as $rowNumber => $values) {
            if ($rowNumber >= $headerRow) {
                return array_map(fn ($value) => trim((string) $value), $values);
            }
        }

        return [];
    }

    /**
     * Cell values per row, positional (missing cells are null), keyed by the
     * Excel row number. Empty rows are skipped.
     *
     * @return Generator<int, list<mixed>>
     */
    private function rawRows(string $sheet): Generator
    {
        if (! isset($this->sheets[$sheet])) {
            throw new RuntimeException("الورقة \"{$sheet}\" غير موجودة في الملف.");
        }

        $strings = $this->sharedStrings();
        $reader = new XMLReader;
        $reader->open('zip://'.$this->path.'#'.$this->sheets[$sheet]);

        $values = [];
        $column = -1;
        $rowNumber = 0;

        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                    $values = [];
                    $column = -1;
                    $rowNumber = (int) $reader->getAttribute('r') ?: $rowNumber + 1;
                } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c') {
                    $column = $this->columnIndex((string) $reader->getAttribute('r'), $column + 1);
                    $type = (string) $reader->getAttribute('t');

                    if (! $reader->isEmptyElement) {
                        $values[$column] = $this->cellValue($reader, $type, $strings);
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && $values !== []) {
                    $row = array_fill(0, max(array_keys($values)) + 1, null);

                    foreach ($values as $index => $value) {
                        $row[$index] = $value;
                    }

                    yield $rowNumber => $row;
                }
            }
        } finally {
            $reader->close();
        }
    }

    /** Reads the <c> element's value, leaving the reader on its end tag. */
    private function cellValue(XMLReader $reader, string $type, array $strings): mixed
    {
        $text = null;
        $depth = $reader->depth;

        while ($reader->read() && ! ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
            if ($reader->nodeType === XMLReader::ELEMENT && in_array($reader->localName, ['v', 't'], true)) {
                $text = ($text ?? '').$reader->readString();
            }
        }

        if ($text === null) {
            return null;
        }

        return match ($type) {
            's' => $strings[(int) $text] ?? '',
            'b' => $text === '1',
            'str', 'inlineStr', 'e', 'd' => $text,
            default => is_numeric($text) ? $text + 0 : $text,
        };
    }

    /** @return list<string> */
    private function sharedStrings(): array
    {
        if ($this->sharedStrings !== null) {
            return $this->sharedStrings;
        }

        $this->sharedStrings = [];
        $reader = new XMLReader;

        if (! @$reader->open('zip://'.$this->path.'#xl/sharedStrings.xml')) {
            return $this->sharedStrings;
        }

        $current = null;
        $inPhonetic = false;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                match ($reader->localName) {
                    'si' => $current = '',
                    // Phonetic hints (<rPh>) are not part of the text.
                    'rPh' => $inPhonetic = ! $reader->isEmptyElement,
                    't' => $current !== null && ! $inPhonetic ? $current .= $reader->readString() : null,
                    default => null,
                };
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'rPh') {
                $inPhonetic = false;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                $this->sharedStrings[] = (string) $current;
                $current = null;
            }
        }

        $reader->close();

        return $this->sharedStrings;
    }

    /** "C12" => 2 (zero-based); a cell without a reference follows the previous one. */
    private function columnIndex(string $reference, int $fallback): int
    {
        if (! preg_match('/^([A-Z]+)/', $reference, $match)) {
            return $fallback;
        }

        $index = 0;

        foreach (str_split($match[1]) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index - 1;
    }

    /** @return list<array<string, string>> attributes of every <$name> element */
    private function elements(string $xml, string $name): array
    {
        $reader = new XMLReader;
        $reader->XML($xml);
        $found = [];

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $name) {
                $attributes = [];

                while ($reader->moveToNextAttribute()) {
                    $attributes[$reader->name] = $reader->value;
                }

                $found[] = $attributes;
            }
        }

        return $found;
    }
}
