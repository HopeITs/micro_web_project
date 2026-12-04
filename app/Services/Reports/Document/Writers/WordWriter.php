<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\ContentsPage;
use App\Services\Reports\Document\CoverPage;
use App\Services\Reports\Document\Elements\Cards;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Note;
use App\Services\Reports\Document\Elements\Section;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\ReportDocument;

/**
 * An A4 landscape Word document (.docx) of a report: every report page starts a new sheet, with a header (logo and report
 * title), a footer with page numbers and native editable charts. Right-to-left throughout in Arabic.
 */
final class WordWriter extends ReportWriter
{
    private const DOCUMENT = 'word/document.xml';

    /** Text width of the page in twips (A4 landscape less the side margins), and the same in EMU. */
    private const WIDTH = 14838;

    private const WIDTH_EMU = self::WIDTH * 635;

    private bool $rtl = false;

    private int $drawing = 0;

    private int $charts = 0;

    public function extension(): string
    {
        return 'docx';
    }

    public function contentType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    }

    public function toString(ReportDocument $document): string
    {
        $this->rtl = $document->isRtl();
        $this->drawing = $this->charts = 0;
        $package = new OfficePackage;
        $type = fn (string $name) => 'wordprocessingml.'.$name.'+xml';
        $package->relate('', 'officeDocument', self::DOCUMENT);

        $logo = Brand::logo();
        if ($logo !== null) {
            $package->addDefault('png', 'image/png');
            $package->add('word/media/logo.png', $logo);
        }
        foreach (['styles' => WordParts::styles(), 'settings' => WordParts::settings(), 'fontTable' => WordParts::fontTable(), 'numbering' => WordParts::numbering()] as $name => $xml) {
            $package->add('word/'.$name.'.xml', $xml, $type($name));
            $package->relate(self::DOCUMENT, $name, 'word/'.$name.'.xml');
        }

        $headerLogo = $logo === null ? null : $package->relate('word/header1.xml', 'image', 'word/media/logo.png');
        $package->add('word/header1.xml', $this->part('hdr', $this->header($document, $headerLogo)), $type('header'));
        $package->add('word/footer1.xml', $this->part('ftr', $this->footer($document)), $type('footer'));
        $headerId = $package->relate(self::DOCUMENT, 'header', 'word/header1.xml');
        $footerId = $package->relate(self::DOCUMENT, 'footer', 'word/footer1.xml');
        $bodyLogo = $logo !== null && array_filter($document->pages, fn ($page) => $page instanceof CoverPage) !== []
            ? $package->relate(self::DOCUMENT, 'image', 'word/media/logo.png') : null;

        $body = $this->body($package, $document, $bodyLogo);
        // A report that opens with a cover leaves that first sheet without header and footer.
        $section = '<w:sectPr><w:headerReference w:type="default" r:id="'.$headerId.'"/><w:footerReference w:type="default" r:id="'.$footerId.'"/>'
            .'<w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/><w:pgMar w:top="1600" w:right="1000" w:bottom="1000" w:left="1000" w:header="400" w:footer="400" w:gutter="0"/>'
            .($document->pages[0] instanceof CoverPage ? '<w:titlePg/>' : '').($this->rtl ? '<w:bidi/>' : '').'</w:sectPr>';
        $package->add(self::DOCUMENT, $this->part('document', '<w:body>'.$body.$section.'</w:body>'), $type('document.main'));
        $package->addProperties($document->title, $document->locale);

        return $package->toString();
    }

    private function part(string $element, string $content): string
    {
        return Xml::DECLARATION.'<w:'.$element.' xmlns:w="'.Xml::NS_W.'" xmlns:r="'.Xml::NS_R.'" xmlns:a="'.Xml::NS_A.'"'
            .' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .$content.'</w:'.$element.'>';
    }

    private function header(ReportDocument $document, ?string $logo): string
    {
        $logoWidth = 2500;
        $cells = '';
        $grid = [self::WIDTH];
        if ($logo !== null) {
            $grid = [$logoWidth, self::WIDTH - $logoWidth];
            $cells .= $this->tableCell($logoWidth, $this->paragraph($this->picture($logo, 1350000), style: 'TableText'));
        }
        $cells .= $this->tableCell(end($grid), $this->paragraph($this->run($document->title, bold: true, size: 15), style: 'TableText'));
        $bottom = '<w:bottom w:val="single" w:sz="18" w:space="0" w:color="'.Brand::RED.'"/>';

        return $this->table($grid, '<w:tr>'.$cells.'</w:tr>', $bottom).$this->paragraph('', spacing: '<w:spacing w:after="0" w:line="120" w:lineRule="exact"/>');
    }

    private function footer(ReportDocument $document): string
    {
        $rtl = $this->rtl ? '<w:rtl/>' : '';
        $page = $this->run($document->label('page').' ', size: 9, colour: Brand::GREY)
            .'<w:fldSimple w:instr=" PAGE "><w:r><w:rPr><w:b/><w:bCs/><w:color w:val="'.Brand::RED.'"/><w:sz w:val="18"/><w:szCs w:val="18"/>'.$rtl.'</w:rPr><w:t>1</w:t></w:r></w:fldSimple>';

        return $this->paragraph(
            $this->run($document->subtitle ?? $document->title, size: 9, colour: Brand::GREY).'<w:r><w:tab/></w:r>'.$page,
            border: '<w:top w:val="single" w:sz="8" w:space="4" w:color="'.Brand::RED.'"/>',
            tabs: '<w:tab w:val="right" w:pos="'.self::WIDTH.'"/>',
            spacing: '<w:spacing w:after="0"/>',
        );
    }

    private function body(OfficePackage $package, ReportDocument $document, ?string $logo): string
    {
        $estimates = WordPageEstimate::of($document);
        $entries = $document->contentsEntries();
        $bookmarks = [];
        foreach ($entries as $i => $entry) {
            $bookmarks[$entry['page'].':'.$entry['element']] = ['id' => $i, 'name' => '_Report'.($i + 1)];
        }
        $mark = function (string $key, string $runs) use ($bookmarks): string {
            if (! isset($bookmarks[$key])) {
                return $runs;
            }
            ['id' => $id, 'name' => $name] = $bookmarks[$key];

            return '<w:bookmarkStart w:id="'.$id.'" w:name="'.$name.'"/>'.$runs.'<w:bookmarkEnd w:id="'.$id.'"/>';
        };

        $body = '';
        foreach ($document->pages as $p => $page) {
            $new = $p > 0;
            if ($page instanceof CoverPage) {
                $body .= $this->paragraph($logo === null ? '' : $this->picture($logo, 3300000), align: 'center', newPage: $new, spacing: '<w:spacing w:before="900"/>')
                    .$this->paragraph($this->run($page->title), style: 'Title')
                    .$this->paragraph('', border: '<w:bottom w:val="single" w:sz="36" w:space="1" w:color="'.Brand::RED.'"/>', indent: '<w:ind w:left="5400" w:right="5400"/>')
                    .($page->subtitle === null ? '' : $this->paragraph($this->run($page->subtitle), style: 'Subtitle'));
            } elseif ($page instanceof ContentsPage) {
                $body .= $this->paragraph($this->run($page->title ?? $document->label('contents')), style: 'Heading1', newPage: $new)
                    .$this->contents($document, $entries, $bookmarks, $estimates);
            } elseif ($page instanceof ContentPage) {
                $body .= $this->paragraph($mark($p.':', $this->run($page->title)), style: 'Heading1', newPage: $new);
                foreach ($page->elements as $e => $element) {
                    $body .= match (true) {
                        $element instanceof Section => $this->paragraph($mark($p.':'.$e, $this->run($element->title)), style: 'Heading2'),
                        $element instanceof Text => $this->text($element),
                        $element instanceof Cards => $this->cards($element),
                        $element instanceof Table => $this->dataTable($document, $element),
                        $element instanceof Chart => $this->chart($package, $document, $element),
                        $element instanceof Note => $this->paragraph($this->run($element->text), style: 'Note'),
                    };
                }
            }
        }

        return $body;
    }

    private function contents(ReportDocument $document, array $entries, array $bookmarks, array $estimates): string
    {
        $grid = [self::WIDTH - 1700, 1700];
        $head = fn (int $width, string $text, bool $centre) => $this->tableCell($width,
            $this->paragraph($this->run($text, bold: true, colour: Brand::WHITE), style: 'TableText', align: $centre ? 'center' : null), Brand::RED);
        $rows = '<w:tr><w:trPr><w:cantSplit/><w:tblHeader/></w:trPr>'.$head($grid[0], $document->label('section'), false).$head($grid[1], $document->label('page'), true).'</w:tr>';
        $rtl = $this->rtl ? '<w:rtl/>' : '';
        foreach ($entries as $i => $entry) {
            $key = $entry['page'].':'.$entry['element'];
            $name = $bookmarks[$key]['name'];
            $field = fn (string $type) => '<w:r><w:fldChar w:fldCharType="'.$type.'"/></w:r>';
            $number = $field('begin').'<w:r><w:instrText xml:space="preserve"> PAGEREF '.$name.' \h </w:instrText></w:r>'.$field('separate')
                .'<w:r><w:rPr><w:b/><w:bCs/><w:color w:val="'.Brand::RED.'"/>'.$rtl.'</w:rPr><w:t>'.$estimates[$key].'</w:t></w:r>'.$field('end');
            $fill = $i % 2 === 1 ? Brand::STRIPE : null;
            $rows .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>'
                .$this->tableCell($grid[0], $this->paragraph('<w:hyperlink w:anchor="'.$name.'" w:history="1">'.$this->run($entry['title'], size: 12).'</w:hyperlink>', style: 'TableText'), $fill)
                .$this->tableCell($grid[1], $this->paragraph($number, style: 'TableText', align: 'center'), $fill).'</w:tr>';
        }

        return $this->table($grid, $rows).$this->paragraph('', style: 'TableText');
    }

    private function text(Text $text): string
    {
        $body = '';
        foreach ($text->ordered() as $block) {
            $body .= match ($block['kind']) {
                'h' => $this->paragraph($this->run(Input::plain($block['text'])), style: 'SubHeading'),
                'li' => $this->paragraph($this->boldRuns($block['text']), numbered: true, spacing: '<w:spacing w:after="60"/>'),
                default => $this->paragraph($this->boldRuns($block['text'])),
            };
        }

        return $body;
    }

    /** Runs of a text whose "**word**" parts are bold. */
    private function boldRuns(string $text): string
    {
        $runs = '';
        foreach (Input::spans($text) as [$piece, $bold]) {
            $runs .= $this->run($piece, bold: $bold);
        }

        return $runs;
    }

    /** Grey number cards, four to a line, separated by thick white borders. */
    private function cards(Cards $cards): string
    {
        $columns = min(4, count($cards->cards));
        $width = min(3700, intdiv(self::WIDTH, $columns));
        $rows = '';
        foreach (array_chunk($cards->cards, $columns) as $line) {
            $rows .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
            foreach ($line as $card) {
                $value = $card->display();
                $rows .= $this->tableCell($width,
                    $this->paragraph($this->run($value, bold: true, size: mb_strlen($value) <= 14 ? 28 : 14, colour: Brand::RED, rtl: $this->readsRightToLeft($value)), style: 'TableText', align: 'center', rtl: $this->readsRightToLeft($value))
                    .$this->paragraph($this->run($card->label, size: 11, colour: Brand::GREY), style: 'TableText', align: 'center'),
                    Brand::PANEL);
            }
            for ($i = count($line); $i < $columns; $i++) {
                $rows .= $this->tableCell($width, $this->paragraph('', style: 'TableText'));
            }
            $rows .= '</w:tr>';
        }
        $gap = fn (string $edge) => '<w:'.$edge.' w:val="single" w:sz="48" w:space="0" w:color="'.Brand::WHITE.'"/>';

        return $this->table(array_fill(0, $columns, $width), $rows, $gap('top').$gap('left').$gap('bottom').$gap('right').$gap('insideH').$gap('insideV'), true)
            .$this->paragraph('', style: 'TableText');
    }

    private function dataTable(ReportDocument $document, Table $table): string
    {
        $widths = SlidePlanner::columnWidths($table, self::WIDTH);
        $size = count($widths) <= 10 ? null : 8;
        $numeric = [];
        foreach (array_keys($table->headers) as $column) {
            $values = array_filter(array_column($table->rows, $column), fn ($value) => $value !== null && $value !== '');
            $numeric[$column] = $values !== [] && array_filter($values, is_string(...)) === [];
        }
        $line = function (array $values, ?string $fill, string $colour, bool $bold, string $properties = '<w:cantSplit/>', string $borders = '') use ($table, $widths, $numeric, $size) {
            $cells = '';
            foreach ($values as $column => $value) {
                $text = $table->display($value, $column);
                $isNumber = is_int($value) || is_float($value) || $numeric[$column];
                // Only text holding Arabic reads right-to-left, so "-5" or "=1+2" keep their order. Figures sit in the
                // middle; other left-to-right text in an Arabic table is still aligned to the right.
                $rtl = $this->readsRightToLeft($text);
                $align = $isNumber ? 'center' : ($this->rtl && ! $rtl ? 'right' : null);
                $cells .= $this->tableCell($widths[$column], $this->paragraph(
                    $this->run($text, bold: $bold, size: $size, colour: $colour, rtl: $rtl),
                    style: 'TableText', align: $align, rtl: $rtl,
                ), $fill, $borders);
            }

            return '<w:tr><w:trPr>'.$properties.'</w:trPr>'.$cells.'</w:tr>';
        };

        // The header row repeats at the top of every sheet the table runs onto.
        $rows = $line($table->headers, Brand::RED, Brand::WHITE, true, '<w:cantSplit/><w:tblHeader/>');
        foreach ($table->rows as $i => $row) {
            $rows .= $line($row, $i % 2 === 1 ? Brand::STRIPE : null, Brand::INK, false);
        }
        if ($table->total !== null) {
            $rows .= $line($table->total, Brand::TOTAL, Brand::INK, true, borders: '<w:top w:val="single" w:sz="12" w:space="0" w:color="'.Brand::RED.'"/>');
        }
        if ($table->rows === [] && $table->total === null) {
            $rows .= '<w:tr><w:tc><w:tcPr><w:tcW w:w="'.self::WIDTH.'" w:type="dxa"/><w:gridSpan w:val="'.count($widths).'"/></w:tcPr>'
                .$this->paragraph($this->run($document->label('no_data'), colour: Brand::GREY), style: 'TableText').'</w:tc></w:tr>';
        }
        $rule = fn (string $edge) => '<w:'.$edge.' w:val="single" w:sz="4" w:space="0" w:color="'.Brand::LINE.'"/>';

        return ($table->title === null ? '' : $this->paragraph($this->run($table->title), style: 'Caption'))
            .$this->table($widths, $rows, $rule('bottom').$rule('insideH'))
            .$this->paragraph('', style: 'TableText');
    }

    private function chart(OfficePackage $package, ReportDocument $document, Chart $chart): string
    {
        $part = NativeChart::add($package, 'word', ++$this->charts, $chart, $document);
        $id = $package->relate(self::DOCUMENT, 'chart', $part);

        return $this->paragraph($this->inline(
            self::WIDTH_EMU - 100000,
            WordPageEstimate::chartHeight($chart),
            'Chart',
            'http://schemas.openxmlformats.org/drawingml/2006/chart',
            '<c:chart xmlns:c="'.Xml::NS_C.'" r:id="'.$id.'"/>',
        ), align: 'center');
    }

    private function readsRightToLeft(string $text): bool
    {
        return $this->rtl && preg_match('/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text) === 1;
    }

    private function run(string $text, bool $bold = false, ?int $size = null, ?string $colour = null, ?bool $rtl = null): string
    {
        $properties = ($bold ? '<w:b/><w:bCs/>' : '')
            .($colour === null ? '' : '<w:color w:val="'.$colour.'"/>')
            .($size === null ? '' : '<w:sz w:val="'.($size * 2).'"/><w:szCs w:val="'.($size * 2).'"/>')
            .(($rtl ?? $this->rtl) ? '<w:rtl/>' : '');
        $runs = '';
        foreach (explode("\n", $text) as $i => $line) {
            $runs .= '<w:r><w:rPr>'.$properties.'</w:rPr>'.($i > 0 ? '<w:br/>' : '').'<w:t xml:space="preserve">'.Xml::esc($line).'</w:t></w:r>';
        }

        return $runs;
    }

    /** The properties are written in the order the schema fixes. "align" null means the reading side of the paragraph. */
    private function paragraph(
        string $runs,
        ?string $style = null,
        ?string $align = null,
        ?bool $rtl = null,
        bool $newPage = false,
        bool $numbered = false,
        string $border = '',
        string $tabs = '',
        string $spacing = '',
        string $indent = '',
    ): string {
        $properties = ($style === null ? '' : '<w:pStyle w:val="'.$style.'"/>')
            .($newPage ? '<w:pageBreakBefore/>' : '')
            .($numbered ? '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>' : '')
            .($border === '' ? '' : '<w:pBdr>'.$border.'</w:pBdr>')
            .($tabs === '' ? '' : '<w:tabs>'.$tabs.'</w:tabs>')
            .(($rtl ?? $this->rtl) ? '<w:bidi/>' : '')
            .$spacing.$indent
            .($align === null ? '' : '<w:jc w:val="'.$align.'"/>');

        return '<w:p><w:pPr>'.$properties.'</w:pPr>'.$runs.'</w:p>';
    }

    /** With bidiVisual Word puts the first column on the right, so cells are always written in reading order. */
    private function table(array $grid, string $rows, string $borders = '', bool $centred = false): string
    {
        return '<w:tbl><w:tblPr>'.($this->rtl ? '<w:bidiVisual/>' : '').'<w:tblW w:w="'.array_sum($grid).'" w:type="dxa"/>'
            .($centred ? '<w:jc w:val="center"/>' : '')
            .($borders === '' ? '' : '<w:tblBorders>'.$borders.'</w:tblBorders>')
            .'<w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="50" w:type="dxa"/><w:left w:w="108" w:type="dxa"/><w:bottom w:w="50" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            .'<w:tblGrid>'.implode('', array_map(fn (int $width) => '<w:gridCol w:w="'.$width.'"/>', $grid)).'</w:tblGrid>'.$rows.'</w:tbl>';
    }

    private function tableCell(int $width, string $content, ?string $fill = null, string $borders = ''): string
    {
        return '<w:tc><w:tcPr><w:tcW w:w="'.$width.'" w:type="dxa"/>'.($borders === '' ? '' : '<w:tcBorders>'.$borders.'</w:tcBorders>')
            .($fill === null ? '' : '<w:shd w:val="clear" w:color="auto" w:fill="'.$fill.'"/>').'<w:vAlign w:val="center"/></w:tcPr>'.$content.'</w:tc>';
    }

    private function inline(int $width, int $height, string $name, string $uri, string $content): string
    {
        $id = ++$this->drawing;

        return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="'.$width.'" cy="'.$height.'"/>'
            .'<wp:docPr id="'.$id.'" name="'.$name.' '.$id.'"/><wp:cNvGraphicFramePr/>'
            .'<a:graphic><a:graphicData uri="'.$uri.'">'.$content.'</a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    }

    private function picture(string $relationship, int $width): string
    {
        $height = (int) round($width / Brand::LOGO_RATIO);

        return $this->inline($width, $height, 'Logo', 'http://schemas.openxmlformats.org/drawingml/2006/picture',
            '<pic:pic><pic:nvPicPr><pic:cNvPr id="0" name="logo.png" descr="Hope Center"/><pic:cNvPicPr/></pic:nvPicPr>'
            .'<pic:blipFill><a:blip r:embed="'.$relationship.'"/>'.Brand::cropXml().'<a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$width.'" cy="'.$height.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic>');
    }
}
