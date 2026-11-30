<?php

declare(strict_types=1);

namespace App\Services\Reports;

use RuntimeException;
use ZipArchive;

/**
 * X5.6: an Excel workbook (.xlsx) whose sheets are written a piece at a time into files, over as many web requests as it takes,
 * and packed at the end. (The spreadsheet library used elsewhere writes a whole file in one request.) A sheet is open(), any number
 * of row()s and close(). Text is written as inline text, so a worksheet never runs it as a formula; only plain decimals of a column
 * flagged numeric become numbers.
 */
final class StagedWorkbook
{
    /** The longest text a cell holds. */
    public const MAX_CELL = 32767;

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** The start of a sheet with its bold, frozen heading row. */
    public function open(array $headings, bool $rightToLeft): string
    {
        $columns = '';
        foreach (array_values($headings) as $i => $heading) {
            $width = max(12, min(40, mb_strlen((string) $heading) + 6));
            $columns .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.$width.'" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<worksheet xmlns="'.self::MAIN.'">'
            .'<sheetViews><sheetView workbookViewId="0"'.($rightToLeft ? ' rightToLeft="1"' : '').'>'
            .'<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .($columns === '' ? '' : '<cols>'.$columns.'</cols>')
            .'<sheetData><row>'.implode('', array_map(fn ($h) => $this->text($h, 1), array_values($headings))).'</row>';
    }

    /** @param  list<int>  $numeric  zero-based columns written as numbers when the value is a plain decimal of at most 15 digits */
    public function row(array $values, array $numeric = []): string
    {
        $cells = '';
        foreach (array_values($values) as $i => $value) {
            $text = $value === null ? '' : (string) $value;
            if ($text === '') {
                $cells .= '<c/>';
            } elseif (in_array($i, $numeric, true) && preg_match('/\A-?\d{1,15}(\.\d{1,6})?\z/', $text) === 1 && strlen(str_replace(['-', '.'], '', $text)) <= 15) {
                $cells .= '<c><v>'.$text.'</v></c>';
            } else {
                $cells .= $this->text($text);
            }
        }

        return '<row>'.$cells.'</row>';
    }

    public function close(): string
    {
        return '</sheetData></worksheet>';
    }

    /**
     * Names Excel accepts: at most 31 characters, without []:*?/\ and each one different.
     *
     * @param  list<string>  $wanted
     * @return list<string>
     */
    public function sheetNames(array $wanted): array
    {
        $names = [];
        $taken = [];
        foreach ($wanted as $name) {
            $base = trim(preg_replace('/\s+/u', ' ', str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $this->clean($name))), " '");
            $base = $base === '' ? 'Sheet' : $base;
            $candidate = rtrim(mb_substr($base, 0, 31), " '");
            for ($n = 2; isset($taken[mb_strtolower($candidate)]); $n++) {
                $candidate = rtrim(mb_substr($base, 0, 31 - strlen(" {$n}")), " '")." {$n}";
            }
            $taken[mb_strtolower($candidate)] = true;
            $names[] = $candidate;
        }

        return $names;
    }

    /**
     * Packs the closed sheet files and a last, two-column definitions sheet.
     *
     * @param  list<string>  $names  one per sheet file, then the definitions sheet
     * @param  list<string>  $sheets  the closed sheet files, in order
     * @param  list<array{0: string, 1: string}>  $definitions
     */
    public function save(string $path, array $names, array $sheets, array $definitions, bool $rightToLeft): void
    {
        $last = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<worksheet xmlns="'.self::MAIN.'">'
            .'<sheetViews><sheetView workbookViewId="0"'.($rightToLeft ? ' rightToLeft="1"' : '').'/></sheetViews>'
            .'<cols><col min="1" max="1" width="34" customWidth="1"/><col min="2" max="2" width="110" customWidth="1"/></cols><sheetData>'
            .implode('', array_map(fn ($line) => '<row>'.$this->text($line[0], 1).$this->text($line[1], 2).'</row>', $definitions))
            .$this->close();

        $overrides = $list = $relations = '';
        foreach ($names as $i => $name) {
            $n = $i + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $list .= '<sheet name="'.$this->escape($name).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $relations .= '<Relationship Id="rId'.$n.'" Type="'.self::RELATIONSHIPS.'/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";
        $files = [
            '[Content_Types].xml' => ['text' => $head.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$overrides.'</Types>'],
            '_rels/.rels' => ['text' => $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="'.self::RELATIONSHIPS.'/officeDocument" Target="xl/workbook.xml"/></Relationships>'],
            'xl/workbook.xml' => ['text' => $head.'<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::RELATIONSHIPS.'"><sheets>'.$list.'</sheets></workbook>'],
            'xl/_rels/workbook.xml.rels' => ['text' => $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations
                .'<Relationship Id="rId'.(count($names) + 1).'" Type="'.self::RELATIONSHIPS.'/styles" Target="styles.xml"/></Relationships>'],
            // 0 plain, 1 bold heading, 2 wrapped text (definitions)
            'xl/styles.xml' => ['text' => $head.'<styleSheet xmlns="'.self::MAIN.'">'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf></cellXfs>'
                .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>'],
        ];
        foreach ([...$sheets, null] as $i => $sheet) {
            $files['xl/worksheets/sheet'.($i + 1).'.xml'] = $sheet === null ? ['text' => $last] : ['path' => $sheet];
        }
        $this->zip($path, $files);
    }

    /** @param  array<string, array{path?: string, text?: string}>  $files  name in the archive => a file on disk or the text itself */
    public function zip(string $path, array $files): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export file could not be created.');
        }
        foreach ($files as $name => $file) {
            $added = isset($file['path']) ? $zip->addFile($file['path'], $name) : $zip->addFromString($name, $file['text']);
            if (! $added) {
                throw new RuntimeException('The export file could not be written.');
            }
        }
        if (! $zip->close()) {
            throw new RuntimeException('The export file could not be saved.');
        }
    }

    private function text(mixed $value, int $style = 0): string
    {
        $text = mb_substr($this->clean((string) $value), 0, self::MAX_CELL);

        return '<c t="inlineStr"'.($style === 0 ? '' : ' s="'.$style.'"').'><is><t xml:space="preserve">'.$this->escape($text).'</t></is></c>';
    }

    /** Without the bytes and characters XML cannot carry. */
    private function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }

    private function escape(string $text): string
    {
        // A carriage return would be folded into a line feed by the XML reader.
        return str_replace("\r", '&#13;', htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
    }
}
