<?php

declare(strict_types=1);

namespace App\Services\Papers;

use ZipArchive;

/**
 * Writes editable Word documents using the official paper layout.
 */
final class DocxWriter
{
    private string $body = '';

    private const PAGE_WIDTH = 10546; // A4 with 12 mm margins on each side, in twips.

    public function __construct(private bool $rtl, private string $cityCode) {}

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }

    private function run(string $text, bool $bold = false, int $size = 18, string $color = '231F20', ?bool $rtl = null): string
    {
        $rpr = '<w:rFonts w:ascii="Somar Sans" w:hAnsi="Somar Sans" w:cs="Somar Sans"/>'
            .($bold ? '<w:b/><w:bCs/>' : '').'<w:color w:val="'.$color.'"/><w:sz w:val="'.$size.'"/><w:szCs w:val="'.$size.'"/>'
            .(($rtl ?? $this->rtl) ? '<w:rtl/>' : '');
        $out = '';
        foreach (preg_split('/\R/u', $text) as $i => $line) {
            $out .= '<w:r><w:rPr>'.$rpr.'</w:rPr>'.($i > 0 ? '<w:br/>' : '').'<w:t xml:space="preserve">'.self::esc($line).'</w:t></w:r>';
        }

        return $out;
    }

    private function p(string $runs, string $layout = '', string $alignment = '', string $flow = ''): string
    {
        // Word mirrors legacy w:jc left/right values when w:bidi is enabled.
        // "left" is the leading edge for both LTR and bidi paragraphs.
        $alignment = $alignment ?: 'left';

        return '<w:p><w:pPr>'.$flow.($this->rtl ? '<w:bidi/>' : '').$layout.'<w:jc w:val="'.$alignment.'"/></w:pPr>'.$runs.'</w:p>';
    }

    public function title(string $text): self
    {
        $this->body .= $this->p($this->run($text, true, 34), '<w:spacing w:before="57" w:after="227"/>',
            'center', '<w:keepNext/>');

        return $this;
    }

    public function bar(string $text, bool $newPage = false): self
    {
        $this->body .= $this->p($this->run($text, true, 24, 'FFFFFF'),
            '<w:shd w:val="clear" w:fill="B9382B"/><w:spacing w:before="113" w:after="170"/>',
            'center', '<w:keepNext/>'.($newPage ? '<w:pageBreakBefore/>' : ''));

        return $this;
    }

    public function question(string $text): self
    {
        $this->body .= $this->p($this->run($text, true), '<w:spacing w:before="170" w:after="28"/>', flow: '<w:keepNext/>');

        return $this;
    }

    /** @param list<array{string, string|int|null}> $fields */
    public function fields(array $fields): self
    {
        $cells = array_map(fn (array $field) => $this->cell(
            $this->p($this->run($field[0].' ').$this->run((string) $field[1]),
                '<w:pBdr><w:bottom w:val="dotted" w:sz="4" w:color="444444"/></w:pBdr><w:spacing w:after="62"/>', 'center'),
        ), $fields);
        $this->body .= $this->grid(array_fill(0, count($cells), self::PAGE_WIDTH / count($cells)), $this->row($cells));

        return $this;
    }

    public function lined(string $text, int $min): self
    {
        $lines = preg_split('/\R/u', $text);
        $rows = '';
        foreach (array_pad($lines, $min, '') as $line) {
            $rows .= $this->row([$this->cell($this->p($this->run($line), '<w:spacing w:line="340" w:lineRule="atLeast"/>'),
                borders: '<w:bottom w:val="single" w:sz="4" w:color="999999"/>')]);
        }

        $this->body .= $this->grid([self::PAGE_WIDTH], $rows);

        return $this;
    }

    public function option(string $label, string $mark): self
    {
        $borders = $this->borders(['top', 'left', 'bottom', 'right']);
        $this->body .= $this->grid([self::PAGE_WIDTH - 910, 230, 680], $this->row([
            $this->cell($this->p($this->run($label))),
            $this->cell($this->p('')),
            $this->cell($this->p($this->run($mark, size: 18, rtl: false), '<w:spacing w:line="284" w:lineRule="atLeast"/>', 'center'), borders: $borders),
        ]));

        return $this;
    }

    /** @param list<string> $header @param list<list<string>> $rows @param list<int> $percentages */
    public function table(array $header, array $rows, int $min, array $percentages): self
    {
        $widths = array_map(fn (int $percent) => self::PAGE_WIDTH * $percent / 100, $percentages);
        $tableRow = fn (array $values, bool $heading) => $this->row(array_map(fn ($value) => $this->cell(
            $this->p($this->run((string) $value, $heading, 16), '<w:spacing w:before="28" w:after="28"/>', 'center'),
            $heading ? 'E7E7E8' : '',
        ), $values), '<w:trHeight w:val="340" w:hRule="atLeast"/>'.($heading ? '<w:tblHeader/>' : ''));

        $content = $tableRow($header, true);
        foreach (array_pad($rows, $min, array_fill(0, count($header), '')) as $row) {
            $content .= $tableRow(array_values($row), false);
        }
        $this->body .= $this->grid($widths, $content, $this->borders(['top', 'left', 'bottom', 'right', 'insideH', 'insideV']));

        return $this;
    }

    private function borders(array $edges): string
    {
        return implode('', array_map(fn ($edge) => '<w:'.$edge.' w:val="single" w:sz="4" w:color="8A8A8A"/>', $edges));
    }

    private function cell(string $paragraph, string $fill = '', string $borders = ''): string
    {
        return '<w:tc><w:tcPr>'.($borders === '' ? '' : '<w:tcBorders>'.$borders.'</w:tcBorders>')
            .($fill === '' ? '' : '<w:shd w:val="clear" w:fill="'.$fill.'"/>').'<w:vAlign w:val="center"/></w:tcPr>'.$paragraph.'</w:tc>';
    }

    private function row(array $cells, string $properties = ''): string
    {
        return '<w:tr><w:trPr><w:cantSplit/>'.$properties.'</w:trPr>'.implode('', $cells).'</w:tr>';
    }

    private function grid(array $widths, string $rows, string $borders = ''): string
    {
        $columns = implode('', array_map(fn ($width) => '<w:gridCol w:w="'.round($width).'"/>', $widths));

        return '<w:tbl><w:tblPr>'.($this->rtl ? '<w:bidiVisual/>' : '').'<w:tblW w:w="5000" w:type="pct"/>'
            .($borders === '' ? '' : '<w:tblBorders>'.$borders.'</w:tblBorders>')
            .'<w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>'.$columns.'</w:tblGrid>'.$rows.'</w:tbl>'
            .$this->p('', '<w:spacing w:after="0" w:line="50" w:lineRule="exact"/>');
    }

    private function header(): string
    {
        // The print letterhead is a 2480 × 425 PNG, scaled to the 186 mm text area.
        return <<<'XML'
            <w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
                xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
                xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
                xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
                xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">
                <w:p><w:pPr><w:spacing w:after="0"/><w:jc w:val="center"/></w:pPr><w:r><w:drawing><wp:inline>
                    <wp:extent cx="6696000" cy="1147500"/><wp:docPr id="1" name="Hope Center letterhead" descr="Hope Center"/>
                    <a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>
                        <pic:nvPicPr><pic:cNvPr id="0" name="checklist-header.png"/><pic:cNvPicPr/></pic:nvPicPr>
                        <pic:blipFill><a:blip r:embed="rIdImage"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>
                        <pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="6696000" cy="1147500"/></a:xfrm>
                            <a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>
                    </pic:pic></a:graphicData></a:graphic>
                </wp:inline></w:drawing></w:r></w:p>
            </w:hdr>
            XML;
    }

    private function footer(string $ns): string
    {
        $footer = PaperCity::footer($this->cityCode);
        $line = $this->run('Address: ', true, 17, 'BE1F24', false).$this->run($footer['address'].'   ', size: 17, rtl: false)
            .$this->run('Mobile: ', true, 17, 'BE1F24', false).$this->run($footer['mobile'], size: 17, rtl: false);
        $pages = $this->run('PAGE: ', size: 14, color: '6D6E71', rtl: false).'<w:fldSimple w:instr="PAGE"/>'
            .$this->run('/', size: 14, color: '6D6E71', rtl: false).'<w:fldSimple w:instr="NUMPAGES"/>';
        $paragraph = '<w:p><w:pPr><w:bidi w:val="0"/><w:spacing w:after="36"/><w:jc w:val="center"/></w:pPr>';

        return '<w:ftr '.$ns.'>'.$paragraph.$line.'</w:p>'.$paragraph.$pages.'</w:p></w:ftr>';
    }

    /** The .docx bytes. */
    public function toString(): string
    {
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $relationship = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $relationships = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $contentType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.';
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document '.$ns.' xmlns:r="'.$relationship.'"><w:body>'.$this->body
            .'<w:sectPr><w:headerReference w:type="default" r:id="rIdHeader"/><w:footerReference w:type="default" r:id="rIdFooter"/>'
            .'<w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="2400" w:right="680" w:bottom="950" w:left="680" w:header="454" w:footer="340" w:gutter="0"/>'
            .($this->rtl ? '<w:bidi/>' : '').'</w:sectPr></w:body></w:document>';
        $zip = new ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/>'
            .'<Override PartName="/word/document.xml" ContentType="'.$contentType.'document.main+xml"/>'
            .'<Override PartName="/word/header1.xml" ContentType="'.$contentType.'header+xml"/>'
            .'<Override PartName="/word/footer1.xml" ContentType="'.$contentType.'footer+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="'.$relationships.'">'
            .'<Relationship Id="rId1" Type="'.$relationship.'/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', $document);
        $zip->addFromString('word/_rels/document.xml.rels', '<Relationships xmlns="'.$relationships.'">'
            .'<Relationship Id="rIdHeader" Type="'.$relationship.'/header" Target="header1.xml"/>'
            .'<Relationship Id="rIdFooter" Type="'.$relationship.'/footer" Target="footer1.xml"/></Relationships>');
        $zip->addFromString('word/header1.xml', $this->header());
        $zip->addFromString('word/_rels/header1.xml.rels', '<Relationships xmlns="'.$relationships.'">'
            .'<Relationship Id="rIdImage" Type="'.$relationship.'/image" Target="media/checklist-header.png"/></Relationships>');
        $zip->addFile(public_path('assets/brand/checklist-header.png'), 'word/media/checklist-header.png');
        $zip->addFromString('word/footer1.xml', $this->footer($ns));
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
