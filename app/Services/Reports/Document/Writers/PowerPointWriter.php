<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\Elements\Cards;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Note;
use App\Services\Reports\Document\Elements\Section;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\ReportDocument;

/**
 * A 16:9 PowerPoint presentation (.pptx) of a report: one slide per page, long tables and texts continued on further
 * slides, native editable charts. The header, footer and slide number live in the slide master. Positions are mirrored
 * for Arabic.
 */
final class PowerPointWriter extends ReportWriter
{
    private bool $rtl = false;

    private int $shapeId = 1;

    private int $charts = 0;

    public function extension(): string
    {
        return 'pptx';
    }

    public function contentType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    }

    public function toString(ReportDocument $document): string
    {
        $this->rtl = $document->isRtl();
        $this->charts = 0;
        $slides = SlidePlanner::plan($document);
        $package = new OfficePackage;
        $type = fn (string $name) => 'presentationml.'.$name.'+xml';
        $presentation = 'ppt/presentation.xml';
        $master = 'ppt/slideMasters/slideMaster1.xml';
        $theme = 'ppt/theme/theme1.xml';
        $layouts = ['content' => 'ppt/slideLayouts/slideLayout1.xml', 'cover' => 'ppt/slideLayouts/slideLayout2.xml'];

        $logo = Brand::logo();
        if ($logo !== null) {
            $package->addDefault('png', 'image/png');
            $package->add('ppt/media/logo.png', $logo);
        }
        $package->add($theme, PowerPointTheme::xml(), 'theme+xml');

        // Slide master and its two layouts.
        $layoutIds = '';
        $i = 1;
        foreach ($layouts as $layout) {
            $layoutIds .= '<p:sldLayoutId id="'.(2147483648 + $i++).'" r:id="'.$package->relate($master, 'slideLayout', $layout).'"/>';
        }
        $package->relate($master, 'theme', $theme);
        $logoId = $logo === null ? null : $package->relate($master, 'image', 'ppt/media/logo.png');
        $package->add($master, $this->master($document, $layoutIds, $logoId), $type('slideMaster'));
        foreach ($layouts as $kind => $layout) {
            $package->add($layout, $this->layout($kind), $type('slideLayout'));
            $package->relate($layout, 'slideMaster', $master);
        }

        // Presentation and its slides.
        $package->relate('', 'officeDocument', $presentation);
        $masterId = $package->relate($presentation, 'slideMaster', $master);
        $slideIds = '';
        foreach ($slides as $n => $slide) {
            $part = 'ppt/slides/slide'.($n + 1).'.xml';
            $package->relate($part, 'slideLayout', $layouts[$slide['kind'] === 'cover' ? 'cover' : 'content']);
            $shapes = $this->slide($package, $part, $document, $slide, $logo !== null);
            $package->add($part, $this->root('sld', '<p:cSld><p:spTree>'.$this->tree().$shapes.'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr>'), $type('slide'));
            $slideIds .= '<p:sldId id="'.(256 + $n).'" r:id="'.$package->relate($presentation, 'slide', $part).'"/>';
        }
        $package->relate($presentation, 'theme', $theme);
        foreach (['presProps' => 'presentationPr', 'viewProps' => 'viewPr'] as $name => $element) {
            $package->add('ppt/'.$name.'.xml', $this->root($element, '', 'p'), $type($name));
            $package->relate($presentation, $name, 'ppt/'.$name.'.xml');
        }
        $package->add('ppt/tableStyles.xml', Xml::DECLARATION.'<a:tblStyleLst xmlns:a="'.Xml::NS_A.'" def="{5C22544A-7EE6-4342-B048-85BDC9FD1C3A}"/>', $type('tableStyles'));
        $package->relate($presentation, 'tableStyles', 'ppt/tableStyles.xml');

        $package->add($presentation, $this->root(
            'presentation',
            '<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="'.$masterId.'"/></p:sldMasterIdLst><p:sldIdLst>'.$slideIds.'</p:sldIdLst>'
            .'<p:sldSz cx="'.SlidePlanner::WIDTH.'" cy="'.SlidePlanner::HEIGHT.'"/><p:notesSz cx="'.SlidePlanner::HEIGHT.'" cy="9144000"/>',
            'p',
            ' rtl="'.(int) $this->rtl.'" saveSubsetFonts="1"',
        ), $type('presentation.main'));
        $package->addProperties($document->title, $document->locale);

        return $package->toString();
    }

    private function root(string $element, string $content, string $prefix = 'p', string $attributes = ''): string
    {
        return Xml::DECLARATION.'<'.$prefix.':'.$element.' xmlns:a="'.Xml::NS_A.'" xmlns:r="'.Xml::NS_R.'" xmlns:p="'.Xml::NS_P.'"'.$attributes.'>'
            .$content.'</'.$prefix.':'.$element.'>';
    }

    private function tree(): string
    {
        return '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/>';
    }

    private function master(ReportDocument $document, string $layoutIds, ?string $logoId): string
    {
        $this->shapeId = 1;
        $left = SlidePlanner::LEFT;
        $width = SlidePlanner::CONTENT_WIDTH;
        [$titleX, $titleWidth] = $logoId === null ? [$left, $width] : [$left + 1750000, $width - 1750000];

        $shapes = $this->placeholder('title', $this->x($titleX, $titleWidth), 230000, $titleWidth, 640000);
        if ($logoId !== null) {
            $logoWidth = 1550000;
            $shapes .= $this->picture($logoId, $this->x($left, $logoWidth), 280000, $logoWidth);
        }
        $shapes .= $this->box($left, 930000, $width, 38100, Brand::RED)
            .$this->box($left, 6370000, $width, 12700, Brand::RED)
            .$this->textBox($this->x($left, $width - 900000), 6430000, $width - 900000, 320000,
                $this->paragraph($document->subtitle ?? $document->title, 10, Brand::GREY), 'ctr')
            .$this->textBox($this->x($left + $width - 700000, 700000), 6430000, 700000, 320000, $this->slideNumber(), 'ctr');

        $level = fn (int $size) => '<a:lvl1pPr algn="'.($this->rtl ? 'r' : 'l').'" rtl="'.(int) $this->rtl.'"><a:defRPr sz="'.$size.'">'
            .'<a:solidFill><a:schemeClr val="tx2"/></a:solidFill><a:latin typeface="+mn-lt"/><a:cs typeface="+mn-cs"/></a:defRPr></a:lvl1pPr>';

        return $this->root('sldMaster', '<p:cSld><p:bg><p:bgPr><a:solidFill><a:srgbClr val="'.Brand::WHITE.'"/></a:solidFill><a:effectLst/></p:bgPr></p:bg>'
            .'<p:spTree>'.$this->tree().$shapes.'</p:spTree></p:cSld>'
            .'<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            .'<p:sldLayoutIdLst>'.$layoutIds.'</p:sldLayoutIdLst>'
            .'<p:txStyles><p:titleStyle>'.$level(2400).'</p:titleStyle><p:bodyStyle>'.$level(1600).'</p:bodyStyle><p:otherStyle>'.$level(1400).'</p:otherStyle></p:txStyles>');
    }

    private function layout(string $kind): string
    {
        $this->shapeId = 1;
        $left = SlidePlanner::LEFT;
        $width = SlidePlanner::CONTENT_WIDTH;
        $cover = $kind === 'cover';
        $shapes = $cover
            ? $this->placeholder('ctrTitle', $left, 2350000, $width, 1550000).$this->placeholder('subTitle', $left, 4250000, $width, 1000000)
            : $this->placeholder('title', $this->x($left + 1750000, $width - 1750000), 230000, $width - 1750000, 640000);

        return $this->root('sldLayout',
            '<p:cSld name="'.($cover ? 'Cover' : 'Report page').'"><p:spTree>'.$this->tree().$shapes.'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr>',
            'p', ' type="'.($cover ? 'title' : 'titleOnly').'" preserve="1"'.($cover ? ' showMasterSp="0"' : ''));
    }

    private function slide(OfficePackage $package, string $part, ReportDocument $document, array $slide, bool $hasLogo): string
    {
        $this->shapeId = 1;
        if ($slide['kind'] === 'cover') {
            return $this->cover($package, $part, $slide, $hasLogo);
        }

        $title = $slide['title'];
        $length = mb_strlen($title);
        $size = $length <= 55 ? 24 : ($length <= 110 ? 18 : 13);
        $shapes = $this->filledPlaceholder('title', $this->paragraph($title, $size, Brand::INK, bold: true));

        if ($slide['kind'] === 'contents') {
            return $shapes.$this->contents($document, $slide['entries']);
        }
        foreach ($slide['blocks'] as $block) {
            $element = $block['element'];
            ['y' => $y, 'h' => $height] = $block;
            $shapes .= match (true) {
                $element instanceof Section => $this->section($element, $y, $height),
                $element instanceof Text => $this->text($block['items'], $y, $height),
                $element instanceof Cards => $this->cards($element, $y),
                $element instanceof Table => $this->dataTable($document, $element, $block),
                $element instanceof Chart => $this->chart($package, $part, $document, $element, $y, $height),
                $element instanceof Note => $this->textBox(SlidePlanner::LEFT, $y, SlidePlanner::CONTENT_WIDTH, $height,
                    $this->paragraph($element->text, 12, Brand::GREY, italic: true)),
            };
        }

        return $shapes;
    }

    private function cover(OfficePackage $package, string $part, array $slide, bool $hasLogo): string
    {
        $shapes = $this->box(0, 0, SlidePlanner::WIDTH, 137160, Brand::RED);
        if ($hasLogo) {
            $width = 3300000;
            $shapes .= $this->picture($package->relate($part, 'image', 'ppt/media/logo.png'), intdiv(SlidePlanner::WIDTH - $width, 2), 750000, $width);
        }
        $size = mb_strlen($slide['title']) <= 60 ? 40 : 26;

        return $shapes
            .$this->filledPlaceholder('ctrTitle', $this->paragraph($slide['title'], $size, Brand::INK, bold: true, align: 'center'))
            .$this->box(intdiv(SlidePlanner::WIDTH - 3000000, 2), 4050000, 3000000, 57150, Brand::RED)
            .$this->filledPlaceholder('subTitle', $this->paragraph($slide['subtitle'] ?? '', 18, Brand::GREY, align: 'center'))
            .$this->box(SlidePlanner::LEFT, 6370000, SlidePlanner::CONTENT_WIDTH, 12700, Brand::RED);
    }

    private function contents(ReportDocument $document, array $entries): string
    {
        $numberWidth = 1300000;
        $widths = [SlidePlanner::CONTENT_WIDTH - $numberWidth, $numberWidth];
        $rows = [$this->row(360000, [
            $this->cell($document->label('section'), 14, Brand::WHITE, Brand::RED, bold: true),
            $this->cell($document->label('slide'), 14, Brand::WHITE, Brand::RED, bold: true, numeric: true),
        ])];
        $height = 360000;
        foreach ($entries as $i => $entry) {
            $fill = $i % 2 === 1 ? Brand::STRIPE : Brand::WHITE;
            $rows[] = $this->row($entry['height'], [
                $this->cell($entry['title'], 15, Brand::INK, $fill),
                $this->cell((string) $entry['number'], 15, Brand::RED, $fill, bold: true, numeric: true),
            ]);
            $height += $entry['height'];
        }

        return $this->table($widths, $rows, SlidePlanner::TOP, $height);
    }

    private function section(Section $section, int $y, int $height): string
    {
        return $this->textBox(SlidePlanner::LEFT, $y, SlidePlanner::CONTENT_WIDTH, $height - 57150,
            $this->paragraph($section->title, mb_strlen($section->title) <= 70 ? 28 : 18, Brand::INK, bold: true, align: 'center'), 'ctr', Brand::PANEL)
            .$this->box(SlidePlanner::LEFT, $y + $height - 57150, SlidePlanner::CONTENT_WIDTH, 57150, Brand::RED);
    }

    private function text(array $items, int $y, int $height): string
    {
        $paragraphs = '';
        foreach ($items as $item) {
            $paragraphs .= ($item['heading'] ?? false)
                ? $this->paragraph($item['text'], 18, Brand::INK, bold: true, after: 300)
                : $this->paragraph($item['text'], 16, Brand::INK, bullet: $item['bullet'], indent: $item['indent'], after: 600, marked: true);
        }

        return $this->textBox(SlidePlanner::LEFT, $y, SlidePlanner::CONTENT_WIDTH, $height, $paragraphs);
    }

    private function cards(Cards $cards, int $y): string
    {
        $shapes = '';
        $gap = SlidePlanner::GAP;
        foreach (array_chunk($cards->cards, SlidePlanner::CARDS_PER_ROW) as $line => $row) {
            // Every line uses the same width of card; a short line is centred.
            $columns = min(SlidePlanner::CARDS_PER_ROW, count($cards->cards));
            $width = min(3500000, intdiv(SlidePlanner::CONTENT_WIDTH - ($columns - 1) * $gap, $columns));
            $start = intdiv(SlidePlanner::WIDTH - count($row) * $width - (count($row) - 1) * $gap, 2);
            foreach ($row as $i => $card) {
                $value = $card->display();
                $size = mb_strlen($value) <= 11 ? 32 : (mb_strlen($value) <= 24 ? 20 : 11);
                $labelSize = mb_strlen($card->label) <= 70 ? 13 : 9;
                $shapes .= $this->textBox(
                    $this->x($start + $i * ($width + $gap), $width),
                    $y + $line * (SlidePlanner::CARD_HEIGHT + $gap),
                    $width,
                    SlidePlanner::CARD_HEIGHT,
                    $this->paragraph($value, $size, Brand::RED, bold: true, align: 'center')
                    .$this->paragraph($card->label, $labelSize, Brand::GREY, align: 'center'),
                    'ctr',
                    Brand::PANEL,
                );
            }
        }

        return $shapes;
    }

    private function dataTable(ReportDocument $document, Table $table, array $block): string
    {
        $size = SlidePlanner::tableFont($table);
        $widths = SlidePlanner::columnWidths($table, SlidePlanner::CONTENT_WIDTH);
        $numeric = [];
        foreach (array_keys($table->headers) as $column) {
            $values = array_filter(array_column($table->rows, $column), fn ($value) => $value !== null && $value !== '');
            $numeric[$column] = $values !== [] && array_filter($values, is_string(...)) === [];
        }
        $line = function (array $values, string $fill, string $colour, bool $bold, ?string $rule = null) use ($table, $widths, $size, $numeric) {
            $cells = [];
            foreach ($values as $column => $value) {
                $isNumber = is_int($value) || is_float($value) || $numeric[$column];
                $cells[] = $this->cell($table->display($value, $column), $size, $colour, $fill, $bold, $isNumber, $rule);
            }

            return $this->row(SlidePlanner::rowHeight($table, $values, $widths), $cells);
        };

        $rows = [$line($table->headers, Brand::RED, Brand::WHITE, true)];
        for ($i = $block['from']; $i < $block['from'] + $block['count']; $i++) {
            $rows[] = $line($table->rows[$i], $i % 2 === 1 ? Brand::STRIPE : Brand::WHITE, Brand::INK, false);
        }
        if ($block['total']) {
            $rows[] = $line($table->total, Brand::TOTAL, Brand::INK, true, Brand::RED);
        }
        if ($table->rows === [] && $table->total === null) {
            $span = count($widths);
            $cells = [$this->cell($document->label('no_data'), $size, Brand::GREY, Brand::WHITE, numeric: false, span: $span)];
            for ($i = 1; $i < $span; $i++) {
                $cells[] = $this->cell('', $size, Brand::GREY, Brand::WHITE, merged: true);
            }
            $rows[] = $this->row(320000, $cells);
        }

        $shapes = '';
        $y = $block['y'];
        $height = $block['h'];
        if ($table->title !== null) {
            $title = $block['from'] === 0 ? $table->title : $document->label('continued', ['title' => $table->title]);
            $shapes .= $this->textBox(SlidePlanner::LEFT, $y, SlidePlanner::CONTENT_WIDTH, SlidePlanner::TABLE_TITLE,
                $this->paragraph($title, mb_strlen($title) <= 100 ? 15 : 10, Brand::INK, bold: true), 'ctr');
            $y += SlidePlanner::TABLE_TITLE;
            $height -= SlidePlanner::TABLE_TITLE;
        }

        return $shapes.$this->table($widths, $rows, $y, $height);
    }

    private function chart(OfficePackage $package, string $slide, ReportDocument $document, Chart $chart, int $y, int $height): string
    {
        $part = NativeChart::add($package, 'ppt', ++$this->charts, $chart, $document);
        $id = $package->relate($slide, 'chart', $part);

        return $this->frame('Chart', SlidePlanner::LEFT, $y, SlidePlanner::CONTENT_WIDTH, $height,
            'http://schemas.openxmlformats.org/drawingml/2006/chart', '<c:chart xmlns:c="'.Xml::NS_C.'" r:id="'.$id.'"/>');
    }

    /** Mirrors a left position for Arabic. */
    private function x(int $left, int $width): int
    {
        return $this->rtl ? SlidePlanner::WIDTH - $left - $width : $left;
    }

    private function readsRightToLeft(string $text): bool
    {
        return $this->rtl && preg_match('/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text) === 1;
    }

    private function runProperties(string $tag, int $size, string $colour, bool $bold = false, bool $italic = false, ?bool $arabic = null): string
    {
        $font = ' typeface="'.Brand::FONT.'" pitchFamily="34" charset="0"/>';

        return '<a:'.$tag.' lang="'.(($arabic ?? $this->rtl) ? 'ar-SA' : 'en-US').'" sz="'.($size * 100).'" b="'.(int) $bold.'" i="'.(int) $italic.'" dirty="0">'
            .'<a:solidFill><a:srgbClr val="'.$colour.'"/></a:solidFill><a:latin'.$font.'<a:cs'.$font.'</a:'.$tag.'>';
    }

    /**
     * Cuts a right-to-left line where Latin words begin and end: PowerPoint orders mixed text by the language of each run,
     * and a Latin name inside an Arabic run comes out scrambled.
     *
     * @return list<array{string, bool}> [text, is Arabic]
     */
    private function segments(string $line, bool $rtl): array
    {
        if (! $rtl) {
            return [[$line, false]];
        }
        $parts = preg_split('/([A-Za-z](?:[A-Za-z0-9 .,\'&_\/-]*[A-Za-z0-9])?)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE);
        $segments = [];
        foreach ($parts as $i => $part) {
            if ($part !== '') {
                $segments[] = [$part, $i % 2 === 0];
            }
        }

        return $segments;
    }

    /**
     * @param  string  $align  "start" (the reading side of the document), "center"
     * @param  bool|null  $rtl  by default a paragraph reads right-to-left when it holds Arabic, so "=1+2" or "-5" keep
     *                          their order in an Arabic report; bullets always follow the document
     */
    private function paragraph(
        string $text,
        int $size,
        string $colour,
        bool $bold = false,
        bool $italic = false,
        string $align = 'start',
        ?bool $rtl = null,
        bool $bullet = false,
        bool $indent = false,
        int $after = 0,
        bool $marked = false,
    ): string {
        $rtl ??= $indent ? $this->rtl : $this->readsRightToLeft($text);
        $side = $align === 'center' ? 'ctr' : ($this->rtl ? 'r' : 'l');
        $margin = $indent ? ' '.($rtl ? 'marR' : 'marL').'="342900" indent="'.($bullet ? -342900 : 0).'"' : '';
        $properties = ($after > 0 ? '<a:spcAft><a:spcPts val="'.$after.'"/></a:spcAft>' : '')
            .($bullet ? '<a:buClr><a:srgbClr val="'.Brand::RED.'"/></a:buClr><a:buFont typeface="'.Brand::FALLBACK.'"/><a:buChar char="•"/>' : '<a:buNone/>');
        // Each line is a list of (text, bold) pieces; "**word**" marks bold only when the caller says the text is marked.
        $rows = [[]];
        foreach ($marked ? Input::spans($text) : [[$text, false]] as [$piece, $isBold]) {
            foreach (explode("\n", $piece) as $n => $part) {
                if ($n > 0) {
                    $rows[] = [];
                }
                if ($part !== '') {
                    $rows[array_key_last($rows)][] = [$part, $isBold];
                }
            }
        }
        $lines = [];
        foreach ($rows as $row) {
            $runs = '';
            foreach ($row as [$part, $isBold]) {
                foreach ($this->segments($part, $rtl) as [$segment, $arabic]) {
                    $runs .= '<a:r>'.$this->runProperties('rPr', $size, $colour, $bold || $isBold, $italic, $arabic).'<a:t>'.Xml::esc($segment).'</a:t></a:r>';
                }
            }
            $lines[] = $runs;
        }

        return '<a:p><a:pPr'.$margin.' algn="'.$side.'" rtl="'.(int) $rtl.'">'.$properties.'</a:pPr>'
            .implode('<a:br>'.$this->runProperties('rPr', $size, $colour, $bold, $italic, $rtl).'</a:br>', $lines)
            .$this->runProperties('endParaRPr', $size, $colour, $bold, $italic, $rtl).'</a:p>';
    }

    private function slideNumber(): string
    {
        return '<a:p><a:pPr algn="'.($this->rtl ? 'l' : 'r').'" rtl="0"/><a:fld id="{B6F15528-21DE-4FAA-801E-634DDDAF4B2B}" type="slidenum">'
            .$this->runProperties('rPr', 11, Brand::RED, true).'<a:t>‹#›</a:t></a:fld></a:p>';
    }

    private function shape(string $name, string $nonVisual, string $properties, string $body): string
    {
        $id = ++$this->shapeId;

        return '<p:sp><p:nvSpPr><p:cNvPr id="'.$id.'" name="'.$name.' '.$id.'"/>'.$nonVisual.'</p:nvSpPr><p:spPr>'.$properties.'</p:spPr>'.$body.'</p:sp>';
    }

    private function transform(int $x, int $y, int $width, int $height, string $prefix = 'a'): string
    {
        return '<'.$prefix.':xfrm><a:off x="'.$x.'" y="'.$y.'"/><a:ext cx="'.$width.'" cy="'.$height.'"/></'.$prefix.':xfrm>';
    }

    private function body(string $paragraphs, string $anchor): string
    {
        return '<p:txBody><a:bodyPr wrap="square" lIns="91440" tIns="45720" rIns="91440" bIns="45720" rtlCol="'.(int) $this->rtl.'" anchor="'.$anchor.'">'
            .'<a:normAutofit/></a:bodyPr><a:lstStyle/>'.$paragraphs.'</p:txBody>';
    }

    private function textBox(int $x, int $y, int $width, int $height, string $paragraphs, string $anchor = 't', ?string $fill = null): string
    {
        return $this->shape('Text', '<p:cNvSpPr txBox="1"/><p:nvPr/>',
            $this->transform($x, $y, $width, $height).'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
            .($fill === null ? '<a:noFill/>' : '<a:solidFill><a:srgbClr val="'.$fill.'"/></a:solidFill>'),
            $this->body($paragraphs, $anchor));
    }

    /** A plain coloured rectangle: the accent rules. */
    private function box(int $x, int $y, int $width, int $height, string $fill): string
    {
        return $this->shape('Rule', '<p:cNvSpPr/><p:nvPr userDrawn="1"/>',
            $this->transform($x, $y, $width, $height).'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:solidFill><a:srgbClr val="'.$fill.'"/></a:solidFill><a:ln><a:noFill/></a:ln>', '');
    }

    /** A placeholder as the master and layouts define it. */
    private function placeholder(string $type, int $x, int $y, int $width, int $height): string
    {
        $index = $type === 'subTitle' ? ' idx="1"' : '';

        return $this->shape('Placeholder', '<p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="'.$type.'"'.$index.'/></p:nvPr>',
            $this->transform($x, $y, $width, $height).'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>',
            $this->body('<a:p><a:endParaRPr lang="'.($this->rtl ? 'ar-SA' : 'en-US').'"/></a:p>', $type === 'subTitle' ? 't' : 'ctr'));
    }

    /** A slide's text in a placeholder; position and anchoring come from the layout. */
    private function filledPlaceholder(string $type, string $paragraphs): string
    {
        $index = $type === 'subTitle' ? ' idx="1"' : '';

        return $this->shape('Title', '<p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="'.$type.'"'.$index.'/></p:nvPr>', '',
            '<p:txBody><a:bodyPr><a:normAutofit/></a:bodyPr><a:lstStyle/>'.$paragraphs.'</p:txBody>');
    }

    private function picture(string $relationship, int $x, int $y, int $width): string
    {
        $id = ++$this->shapeId;

        return '<p:pic><p:nvPicPr><p:cNvPr id="'.$id.'" name="Logo '.$id.'" descr="Hope Center"/><p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr userDrawn="1"/></p:nvPicPr>'
            .'<p:blipFill><a:blip r:embed="'.$relationship.'"/>'.Brand::cropXml().'<a:stretch><a:fillRect/></a:stretch></p:blipFill>'
            .'<p:spPr>'.$this->transform($x, $y, $width, (int) round($width / Brand::LOGO_RATIO)).'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>';
    }

    private function frame(string $name, int $x, int $y, int $width, int $height, string $uri, string $content): string
    {
        $id = ++$this->shapeId;

        return '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="'.$id.'" name="'.$name.' '.$id.'"/><p:cNvGraphicFramePr/><p:nvPr/></p:nvGraphicFramePr>'
            .$this->transform($x, $y, $width, $height, 'p').'<a:graphic><a:graphicData uri="'.$uri.'">'.$content.'</a:graphicData></a:graphic></p:graphicFrame>';
    }

    /** With rtl="1" PowerPoint puts the first column on the right, so cells are always written in reading order. */
    private function table(array $widths, array $rows, int $y, int $height): string
    {
        $grid = implode('', array_map(fn (int $width) => '<a:gridCol w="'.$width.'"/>', $widths));

        return $this->frame('Table', SlidePlanner::LEFT, $y, SlidePlanner::CONTENT_WIDTH, $height,
            'http://schemas.openxmlformats.org/drawingml/2006/table',
            '<a:tbl><a:tblPr rtl="'.(int) $this->rtl.'" firstRow="1" bandRow="1"/><a:tblGrid>'.$grid.'</a:tblGrid>'.implode('', $rows).'</a:tbl>');
    }

    private function row(int $height, array $cells): string
    {
        return '<a:tr h="'.$height.'">'.implode('', $cells).'</a:tr>';
    }

    private function cell(
        string $text,
        int $size,
        string $colour,
        string $fill,
        bool $bold = false,
        bool $numeric = false,
        ?string $topRule = null,
        int $span = 1,
        bool $merged = false,
    ): string {
        $none = fn (string $edge) => '<a:'.$edge.' w="0"><a:noFill/></a:'.$edge.'>';
        $rule = fn (string $edge, string $colour, int $width) => '<a:'.$edge.' w="'.$width.'"><a:solidFill><a:srgbClr val="'.$colour.'"/></a:solidFill></a:'.$edge.'>';
        // Figures sit in the middle of their column.
        $paragraph = $this->paragraph($text, $size, $colour, bold: $bold, align: $numeric ? 'center' : 'start');

        return '<a:tc'.($span > 1 ? ' gridSpan="'.$span.'"' : '').($merged ? ' hMerge="1"' : '').'><a:txBody><a:bodyPr/><a:lstStyle/>'.$paragraph.'</a:txBody>'
            .'<a:tcPr marL="91440" marR="91440" marT="45720" marB="45720" anchor="ctr">'
            .$none('lnL').$none('lnR').($topRule === null ? $none('lnT') : $rule('lnT', $topRule, 19050)).$rule('lnB', Brand::LINE, 9525)
            .'<a:solidFill><a:srgbClr val="'.$fill.'"/></a:solidFill></a:tcPr></a:tc>';
    }
}
