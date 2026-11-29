<?php

namespace App\Imports;

use DOMDocument;
use DOMXPath;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use ZipArchive;

class ImportFile
{
    public const array DOCUMENT_EXTENSIONS = ['txt', 'md', 'markdown', 'docx', 'pdf', 'xlsx', 'xls'];

    private const int MAX_DOCUMENT_BYTES = 16 * 1024 * 1024;

    public static function isDocument(string $filename): bool
    {
        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::DOCUMENT_EXTENSIONS, true);
    }

    public static function supportsTables(string $filename): bool
    {
        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['pdf', 'xlsx', 'xls'], true);
    }

    public function read(Mailbox $mailbox, $stream, string $path, object $file): array
    {
        $extension = strtolower(pathinfo($file->filename, PATHINFO_EXTENSION));
        if ($extension !== 'eml' && ! self::isDocument($file->filename)) {
            [$raw, $next, $end] = $mailbox->read($stream, $file->position);

            return [$mailbox->parse($raw), $next, $end];
        }
        if ($extension === 'eml') {
            return [$mailbox->parse(stream_get_contents($stream)), 0, true];
        }
        $body = match ($extension) {
            'txt', 'md', 'markdown' => stream_get_contents($stream),
            'docx' => $this->word($path),
            'pdf' => $this->pdf($path),
            'xlsx', 'xls' => $this->excel($path, $extension),
            default => null,
        };
        $parsed = null;
        if (is_string($body) && trim($body) !== '' && mb_check_encoding($body, 'UTF-8')
            && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $body)) {
            $parsed = [['subject' => $file->filename], str_replace("\r\n", "\n", $body), []];
        }

        return [$parsed, 0, true];
    }

    private function word(string $path): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }
        try {
            $part = $zip->statName('word/document.xml');
            if (! $part || $part['size'] > self::MAX_DOCUMENT_BYTES) {
                return null;
            }
            $xml = $zip->getFromIndex($part['index']);
        } finally {
            $zip->close();
        }
        $dom = new DOMDocument;
        if (! $xml || ! @$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype) {
            return null;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $paragraphs = [];
        foreach ($xpath->query('//w:body//w:p') as $paragraph) {
            $line = '';
            foreach ($xpath->query('.//w:t | .//w:tab | .//w:br', $paragraph) as $node) {
                $line .= match ($node->localName) {
                    'tab' => "\t", 'br' => "\n", default => $node->textContent
                };
            }
            $paragraphs[] = $line;
        }

        return implode("\n", $paragraphs);
    }

    private function pdf(string $path): ?string
    {
        try {
            $result = Process::timeout(20)->run(['pdftotext', '-enc', 'UTF-8', '-nopgbrk', $path, '-']);
        } catch (ProcessTimedOutException) {
            return null;
        }

        return $result->successful() && strlen($result->output()) <= self::MAX_DOCUMENT_BYTES
            ? $result->output()
            : null;
    }

    public function tableCells(string $filename, string $path): iterable
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'pdf' => (new PdfTableCells)->tables($path),
            'xlsx' => $this->excel($path, 'xlsx', tables: true) ?? [],
            'xls' => $this->excel($path, 'xls', tables: true) ?? [],
            default => [],
        };
    }

    private function excel(string $path, string $extension, bool $tables = false): string|array|null
    {
        if ($extension === 'xlsx' && ! $this->hasBoundedArchiveSize($path)) {
            return null;
        }

        try {
            $reader = IOFactory::createReader($extension === 'xlsx' ? IOFactory::READER_XLSX : IOFactory::READER_XLS);
            if (! $reader->canRead($path)) {
                return null;
            }
            $flags = IReader::IGNORE_EMPTY_CELLS | ($tables ? 0 : IReader::READ_DATA_ONLY);
            $workbook = $reader->load($path, $flags);
        } catch (SpreadsheetException) {
            return null;
        }

        try {
            $sheets = [];
            $bytes = 0;
            foreach ($workbook->getWorksheetIterator() as $sheet) {
                $rows = [];
                $leftmostColumn = PHP_INT_MAX;
                foreach ($sheet->getCoordinates() as $coordinate) {
                    $cell = $sheet->getCell($coordinate);
                    $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                    $richText = $value instanceof RichText ? $value : null;
                    if ($value instanceof RichText) {
                        $value = $value->getPlainText();
                    }
                    $text = is_bool($value) ? ($value ? 'TRUE' : 'FALSE') : (string) $value;
                    if (trim($text) === '') {
                        continue;
                    }
                    $bytes += strlen($text) + 1;
                    if ($bytes > self::MAX_DOCUMENT_BYTES) {
                        return null;
                    }
                    if ($tables) {
                        if (is_numeric($value) && Date::isDateTime($cell, $value)) {
                            $text = Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
                        }
                        if ($cell->getStyle()->getFont()->getStrikethrough()) {
                            $text = CellStrikethrough::ALL_CROSSED_OUT.$text;
                        } elseif ($richText !== null) {
                            $text = '';
                            foreach ($richText->getRichTextElements() as $element) {
                                $part = $element->getText();
                                $text .= $element->getFont()?->getStrikethrough() && trim($part, " \t\n\r,") !== ''
                                    ? preg_replace('/[^\s,]+/u', CellStrikethrough::CROSSED_OUT.'$0', $part)
                                    : $part;
                            }
                        }
                        $column = Coordinate::columnIndexFromString($cell->getColumn());
                        $leftmostColumn = min($leftmostColumn, $column);
                        $rows[$cell->getRow()][$column] = $text;
                    } else {
                        $rows[$cell->getRow()][] = $text;
                    }
                }
                if ($tables && $rows !== []) {
                    foreach ($sheet->getMergeCells() as $range) {
                        [[$startColumn, $startRow], [$endColumn, $endRow]] = Coordinate::rangeBoundaries($range);
                        if ($startColumn !== $leftmostColumn || $endColumn !== $leftmostColumn
                            || ! isset($rows[$startRow][$leftmostColumn])) {
                            continue;
                        }
                        foreach ($rows as $rowNumber => $values) {
                            if ($rowNumber > $startRow && $rowNumber <= $endRow && ! isset($values[$leftmostColumn])) {
                                $rows[$rowNumber][$leftmostColumn] = $rows[$startRow][$leftmostColumn];
                            }
                        }
                    }
                    ksort($rows, SORT_NUMERIC);
                    $sheets[] = ['location' => 'Sheet '.$sheet->getTitle(), 'rows' => $rows, 'rowHeader' => $leftmostColumn];
                } elseif ($rows !== []) {
                    $sheets[] = $sheet->getTitle()."\n".implode("\n", array_map(
                        static fn (array $row): string => implode("\t", $row),
                        $rows,
                    ));
                }
            }

            return $tables ? $sheets : implode("\n\n", $sheets);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private function hasBoundedArchiveSize(string $path): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }

        try {
            $bytes = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if ($entry === false) {
                    return false;
                }
                $bytes += $entry['size'];
                if ($bytes > 2 * self::MAX_DOCUMENT_BYTES) {
                    return false;
                }
            }

            return true;
        } finally {
            $zip->close();
        }
    }
}
