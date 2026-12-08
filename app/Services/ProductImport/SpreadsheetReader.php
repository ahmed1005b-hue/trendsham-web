<?php

namespace App\Services\ProductImport;

use DomainException;
use XMLReader;
use ZipArchive;

/**
 * يقرأ أول ورقة من ملف Excel (xlsx) أو ملف CSV كصفوف نصية، بلا مكتبات إضافية.
 * ملف xlsx هو ملف zip فيه XML: نقرأ النصوص المشتركة ثم خلايا الورقة الأولى.
 */
class SpreadsheetReader
{
    /** أكبر حجم لملف XML داخل xlsx بعد فك الضغط (حماية من الملفات المضغوطة المفخخة). */
    private const MAX_XML_BYTES = 30 * 1024 * 1024;

    public const UNREADABLE = 'ما قدرنا نقرأ الملف. احفظه من Excel بصيغة xlsx أو CSV وجرّب مرة تانية.';

    /**
     * @return list<list<string>>
     */
    public function read(string $path, string $extension): array
    {
        return strtolower($extension) === 'csv' ? $this->readCsv($path) : $this->readXlsx($path);
    }

    /** @return list<list<string>> */
    private function readCsv(string $path): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if (! mb_check_encoding($content, 'UTF-8')) {
            // Excel العادي يحفظ CSV العربي بترميز ويندوز العربي
            $converted = function_exists('iconv') ? @iconv('CP1256', 'UTF-8//IGNORE', $content) : false;
            $content = $converted !== false ? $converted : mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
        }

        $firstLine = strtok($content, "\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn (string $d): int => substr_count($firstLine, $d))->first();

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $rows = [];
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $rows[] = array_map(fn ($cell): string => trim((string) $cell), $cells);
        }
        fclose($handle);

        return $rows;
    }

    /** @return list<list<string>> */
    private function readXlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new DomainException(self::UNREADABLE);
        }

        try {
            $sheetPath = $this->firstSheetPath($zip);
            $shared = $this->sharedStrings($zip);

            return $this->sheetRows($this->entry($zip, $sheetPath), $shared);
        } finally {
            $zip->close();
        }
    }

    private function entry(ZipArchive $zip, string $name): string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            throw new DomainException(self::UNREADABLE);
        }
        if ($stat['size'] > self::MAX_XML_BYTES) {
            throw new DomainException('الملف كبير كتير. قسّمه لكذا ملف أصغر.');
        }

        return (string) $zip->getFromName($name);
    }

    private function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = $this->xml($this->entry($zip, 'xl/workbook.xml'));
        $rels = $this->xml($this->entry($zip, 'xl/_rels/workbook.xml.rels'));

        $relId = null;
        foreach ($workbook->getElementsByTagName('sheet') as $sheet) {
            $relId = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            break;
        }

        foreach ($rels->getElementsByTagName('Relationship') as $rel) {
            if ($rel->getAttribute('Id') === $relId) {
                $target = ltrim($rel->getAttribute('Target'), '/');

                return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            }
        }

        throw new DomainException(self::UNREADABLE);
    }

    /** @return list<string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->statName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $strings = [];
        foreach ($this->xml($this->entry($zip, 'xl/sharedStrings.xml'))->getElementsByTagName('si') as $item) {
            $text = '';
            foreach ($item->getElementsByTagName('t') as $t) {
                // نص التلميح الصوتي (rPh) ليس من قيمة الخلية
                if ($t->parentNode?->nodeName !== 'rPh') {
                    $text .= $t->textContent;
                }
            }
            $strings[] = $text;
        }

        return $strings;
    }

    /**
     * @param  list<string>  $shared
     * @return list<list<string>>
     */
    private function sheetRows(string $xml, array $shared): array
    {
        $reader = new XMLReader;
        if (! $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new DomainException(self::UNREADABLE);
        }

        $rows = [];
        $row = null;
        $column = 0;
        $type = '';
        $value = '';
        $inValue = false;

        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $row = [];
                        $column = 0;
                        if ($reader->isEmptyElement) {
                            $rows[] = [];
                            $row = null;
                        }
                        break;
                    case 'c':
                        $ref = (string) $reader->getAttribute('r');
                        $column = $ref !== '' ? $this->columnIndex($ref) : count($row ?? []);
                        $type = (string) $reader->getAttribute('t');
                        $value = '';
                        if ($reader->isEmptyElement && $row !== null) {
                            $row[$column] = '';
                        }
                        break;
                    case 'v':
                    case 't':
                        $inValue = true;
                        break;
                }
            } elseif ($inValue && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $value .= $reader->value;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                switch ($reader->localName) {
                    case 'v':
                    case 't':
                        $inValue = false;
                        break;
                    case 'c':
                        if ($row !== null) {
                            $row[$column] = trim(match ($type) {
                                's' => $shared[(int) $value] ?? '',
                                'b' => $value === '1' ? '1' : '0',
                                default => $value,
                            });
                        }
                        break;
                    case 'row':
                        if ($row !== null) {
                            $rows[] = $this->fill($row);
                        }
                        $row = null;
                        break;
                }
            }
        }
        $reader->close();

        return $rows;
    }

    /**
     * @param  array<int, string>  $cells
     * @return list<string>
     */
    private function fill(array $cells): array
    {
        if ($cells === []) {
            return [];
        }
        $filled = array_fill(0, max(array_keys($cells)) + 1, '');
        foreach ($cells as $index => $cell) {
            $filled[$index] = $cell;
        }

        return $filled;
    }

    /** "C12" → 2 */
    private function columnIndex(string $reference): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($reference)) ?? '';
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    private function xml(string $content): \DOMDocument
    {
        $document = new \DOMDocument;
        if ($content === '' || ! @$document->loadXML($content, LIBXML_NONET)) {
            throw new DomainException(self::UNREADABLE);
        }

        return $document;
    }
}
