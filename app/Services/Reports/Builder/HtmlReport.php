<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\ContentsPage;
use App\Services\Reports\Document\CoverPage;
use App\Services\Reports\Document\Elements\Cards;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Element;
use App\Services\Reports\Document\Elements\Note;
use App\Services\Reports\Document\Elements\Section;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\Document\Writers\Brand;

/**
 * X6.3 R3a: a computed ReportDocument as HTML, for the screen preview and for printing on landscape A4 (the browser's "Save as PDF").
 * The organisation's report look: a header with the logo and the title, red rules, red table headers, striped rows, grey number cards,
 * a footer with the page number; right to left in Arabic. Everything is inline (styles, the logo as data, charts as SVG): no script, no
 * outside file, so it prints exactly as it shows.
 *
 *   page(): a whole HTML page (the print view);  fragment(): the styles and sheets only, to place inside another page (the preview).
 */
final class HtmlReport
{
    private string $noData = '';

    /** @var list<array<int|string, array<int, string>>> the addresses of the numbers, per table or cards element (the screen only) */
    private array $links = [];

    /** A number, with the list behind it when it has one. */
    private static function number(string $shown, ?string $address): string
    {
        return $address === null ? '<bdi>'.self::e($shown).'</bdi>' : '<a class="rd-open" href="'.self::e($address).'"><bdi>'.self::e($shown).'</bdi></a>';
    }

    public function page(ReportDocument $document, bool $printButton = true): string
    {
        $dir = $document->direction();

        return '<!DOCTYPE html><html lang="'.$document->locale.'" dir="'.$dir.'"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
            .'<title>'.self::e($document->title).'</title></head><body class="rd-body">'
            .($printButton ? '<div class="rd-toolbar"><button type="button" onclick="window.print()">'.self::e($this->word($document, 'print')).'</button></div>' : '')
            .$this->fragment($document).'</body></html>';
    }

    /** @param  list<array<int|string, array<int, string>>>  $links  ReportNumberLinks::for(); none in print and files */
    public function fragment(ReportDocument $document, array $links = []): string
    {
        $this->links = $links;
        $rtl = $document->isRtl();
        $this->noData = $document->label('no_data');
        $sheets = [];
        $sectionPages = [];
        foreach ($document->pages as $p => $page) {
            $sectionPages[$p] = count($sheets) + 1;
            $sheets[] = $page;
        }
        $html = '<style>'.$this->css().'</style><div class="rd" dir="'.$document->direction().'" lang="'.$document->locale.'">';
        $total = count($sheets);
        foreach ($document->pages as $p => $page) {
            $number = $p + 1;
            if ($page instanceof CoverPage) {
                $html .= '<section class="rd-sheet rd-cover"><div class="rd-logo rd-logo-big"></div><div class="rd-cover-rule"></div>'
                    .'<h1>'.self::e($page->title).'</h1>'
                    .($page->subtitle !== null ? '<p class="rd-cover-sub">'.self::e($page->subtitle).'</p>' : '')
                    .'</section>';

                continue;
            }
            $html .= '<section class="rd-sheet" id="rd-p'.$p.'">'.$this->header($document);
            if ($page instanceof ContentsPage) {
                $html .= '<h2 class="rd-title">'.self::e($page->title ?? $document->label('contents')).'</h2><ol class="rd-contents">';
                foreach ($document->contentsEntries() as $entry) {
                    $anchor = $entry['element'] === null ? 'rd-p'.$entry['page'] : 'rd-s'.$entry['page'].'-'.$entry['element'];
                    $html .= '<li><a href="#'.$anchor.'"><span>'.self::e($entry['title']).'</span><span class="rd-dots"></span><span class="rd-num">'
                        .$sectionPages[$entry['page']].'</span></a></li>';
                }
                $html .= '</ol>';
            } elseif ($page instanceof ContentPage) {
                $html .= '<h2 class="rd-title">'.self::e($page->title).'</h2><div class="rd-elements">';
                foreach ($page->elements as $e => $element) {
                    $html .= $this->element($element, $rtl, 'rd-s'.$p.'-'.$e);
                }
                $html .= '</div>';
            }
            $html .= '<footer class="rd-footer"><span>'.self::e($document->title).'</span><span>'.self::e($document->label('page')).' '.$number.' / '.$total.'</span></footer></section>';
        }

        return $html.'</div>';
    }

    private function header(ReportDocument $document): string
    {
        return '<header class="rd-header"><div class="rd-logo"></div><div class="rd-header-text"><strong>'.self::e($document->title).'</strong>'
            .($document->subtitle !== null ? '<span>'.self::e($document->subtitle).'</span>' : '').'</div></header>';
    }

    private function element(Element $element, bool $rtl, string $id): string
    {
        return match (true) {
            $element instanceof Section => '<h3 class="rd-section" id="'.$id.'">'.self::e($element->title).'</h3>',
            $element instanceof Text => $this->text($element),
            $element instanceof Note => '<p class="rd-note">'.self::e($element->text).'</p>',
            $element instanceof Cards => $this->cards($element),
            $element instanceof Table => $this->table($element),
            $element instanceof Chart => $this->chart($element, $rtl),
            default => '',
        };
    }

    private function text(Text $text): string
    {
        $html = '';
        $open = false;
        foreach ($text->ordered() as $block) {
            if ($block['kind'] !== 'li' && $open) {
                $html .= '</ul>';
                $open = false;
            }
            if ($block['kind'] === 'li') {
                $html .= $open ? '' : '<ul class="rd-bullets">';
                $open = true;
                $html .= '<li>'.self::bold($block['text'], false).'</li>';
            } elseif ($block['kind'] === 'h') {
                $html .= '<h4 class="rd-subhead">'.self::e(Input::plain($block['text'])).'</h4>';
            } else {
                $html .= '<p class="rd-text">'.self::bold($block['text']).'</p>';
            }
        }

        return $html.($open ? '</ul>' : '');
    }

    /** Escaped text with the "**bold**" parts in <strong>; line ends become <br>. */
    private static function bold(string $text, bool $breaks = true): string
    {
        $html = '';
        foreach (Input::spans($text) as [$piece, $bold]) {
            $piece = $breaks ? nl2br(self::e($piece), false) : self::e($piece);
            $html .= $bold ? '<strong>'.$piece.'</strong>' : $piece;
        }

        return $html;
    }

    private function cards(Cards $cards): string
    {
        $links = array_shift($this->links) ?? [];
        $html = '<div class="rd-cards">';
        foreach ($cards->cards as $i => $card) {
            $value = '<bdi class="rd-card-value">'.self::e($card->display()).'</bdi>';
            $html .= '<div class="rd-card">'.(isset($links[$i][0]) && $card->value != 0 ? '<a class="rd-open" href="'.self::e($links[$i][0]).'">'.$value.'</a>' : $value).'<span class="rd-card-label">'.self::e($card->label).'</span></div>';
        }

        return $html.'</div>';
    }

    private function table(Table $table): string
    {
        $html = '<figure class="rd-table-wrap">'.($table->title !== null ? '<figcaption>'.self::e($table->title).'</figcaption>' : '').'<table class="rd-table"><thead><tr>';
        foreach ($table->headers as $header) {
            $html .= '<th scope="col">'.self::e($header).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        $links = array_shift($this->links) ?? [];
        $row = function (array $cells, array $links) use ($table): string {
            $out = '';
            foreach ($cells as $i => $cell) {
                $numeric = is_int($cell) || is_float($cell);
                $out .= $i === 0 ? '<th scope="row">'.self::e($table->display($cell, $i)).'</th>'
                    : '<td'.($numeric ? ' class="rd-n">'.self::number($table->display($cell, $i), $cell == 0 ? null : ($links[$i] ?? null)) : '>'.self::e($table->display($cell, $i))).'</td>';
            }

            return $out;
        };
        foreach ($table->rows as $r => $cells) {
            $html .= '<tr>'.$row($cells, $links[$r] ?? []).'</tr>';
        }
        $html .= '</tbody>';
        if ($table->total !== null) {
            $html .= '<tfoot><tr>'.$row($table->total, $links['total'] ?? []).'</tr></tfoot>';
        }

        return $html.'</table></figure>';
    }

    private function chart(Chart $chart, bool $rtl): string
    {
        $svg = SvgChart::render($chart, $rtl);

        return '<figure class="rd-chart">'.($chart->title !== null ? '<figcaption>'.self::e($chart->title).'</figcaption>' : '')
            .($svg === '' ? '<p class="rd-note">'.self::e($this->noData).'</p>' : $svg).'</figure>';
    }

    private function word(ReportDocument $document, string $key): string
    {
        return (string) trans('report_compute.'.$key, [], $document->locale);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The logo as a background cropped out of the letterhead (Brand::LOGO_CROP), embedded once. */
    private function logoCss(): string
    {
        $bytes = Brand::logo();
        if ($bytes === null) {
            return '.rd-logo{display:none}';
        }
        $c = array_map(fn ($v) => $v / 100000, Brand::LOGO_CROP);
        $width = 1 - $c['l'] - $c['r'];
        $height = 1 - $c['t'] - $c['b'];
        $x = $c['l'] + $c['r'] > 0 ? $c['l'] / ($c['l'] + $c['r']) * 100 : 0;
        $y = $c['t'] + $c['b'] > 0 ? $c['t'] / ($c['t'] + $c['b']) * 100 : 0;

        return '.rd-logo{background-image:url(data:image/png;base64,'.base64_encode($bytes).');background-repeat:no-repeat;'
            .'background-size:'.round(100 / $width, 3).'% '.round(100 / $height, 3).'%;background-position:'.round($x, 3).'% '.round($y, 3).'%;'
            .'aspect-ratio:'.Brand::LOGO_RATIO.';height:15mm}';
    }

    private function css(): string
    {
        $red = '#'.Brand::RED;
        $ink = '#'.Brand::INK;
        $grey = '#'.Brand::GREY;
        $line = '#'.Brand::LINE;
        $panel = '#'.Brand::PANEL;
        $stripe = '#'.Brand::STRIPE;
        $total = '#'.Brand::TOTAL;

        return <<<CSS
@page{size:A4 landscape;margin:0}
.rd-body{margin:0;background:#E9E9EA}
.rd-toolbar{position:sticky;top:0;z-index:2;padding:8px 16px;background:#FFFFFF;border-bottom:1px solid {$line};text-align:center}
.rd-toolbar button{font:inherit;padding:6px 18px;border:1px solid {$red};background:{$red};color:#FFFFFF;border-radius:4px;cursor:pointer}
.rd{font-family:'Somar Sans',Tahoma,Arial,sans-serif;color:{$ink};font-size:11pt;line-height:1.5;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.rd *{box-sizing:border-box}
.rd-sheet{width:297mm;min-height:210mm;margin:12px auto;padding:10mm 14mm 8mm;background:#FFFFFF;box-shadow:0 1px 4px rgba(0,0,0,.18);display:flex;flex-direction:column;page-break-after:always;break-after:page;position:relative}
.rd-header{display:flex;align-items:center;gap:12px;border-bottom:2px solid {$red};padding-bottom:4mm;margin-bottom:5mm}
.rd-header-text{display:flex;flex-direction:column}
.rd-header-text strong{font-size:12pt}
.rd-header-text span{font-size:9pt;color:{$grey}}
.rd-title{font-size:17pt;margin:0 0 4mm;color:{$ink}}
.rd-section{font-size:14pt;color:{$red};margin:2mm 0 3mm;padding-bottom:1mm;border-bottom:1px solid {$red}}
.rd-elements{display:flex;flex-direction:column;gap:4mm;flex:1}
.rd-text{margin:0}
.rd-subhead{margin:.6em 0 .2em;font-size:1.05em}
.rd-bullets{margin:0;padding-inline-start:7mm}
.rd-note{margin:0;font-size:9pt;color:{$grey}}
.rd-cards{display:flex;flex-wrap:wrap;gap:4mm}
.rd-card{flex:1 1 40mm;max-width:70mm;background:{$panel};border-top:3px solid {$red};padding:3mm 4mm;display:flex;flex-direction:column;align-items:center;text-align:center;break-inside:avoid}
.rd-card-value{font-size:20pt;font-weight:700;color:{$ink}}
.rd-card-label{font-size:9.5pt;color:{$grey}}
.rd figure{margin:0;break-inside:avoid}
.rd figcaption{font-weight:700;margin-bottom:2mm}
.rd-table{width:100%;border-collapse:collapse;font-size:10pt}
.rd-table thead{display:table-header-group}
.rd-table th,.rd-table td{border:1px solid {$line};padding:1.5mm 2.5mm;text-align:start}
.rd-table thead th{background:{$red};color:#FFFFFF;font-weight:700}
.rd-table tbody tr:nth-child(even){background:{$stripe}}
.rd-table tbody th{font-weight:400}
.rd-table tfoot th,.rd-table tfoot td{background:{$total};font-weight:700}
.rd-table td.rd-n{text-align:center;white-space:nowrap}
.rd-chart .rd-svg{width:100%;height:auto;max-height:150mm;display:block}
.rd-contents{list-style:none;margin:0;padding:0;font-size:12pt}
.rd-contents li a{display:flex;gap:3mm;color:{$ink};text-decoration:none;padding:1.5mm 0}
.rd-contents .rd-dots{flex:1;border-bottom:1px dotted {$grey};margin-bottom:1.5mm}
.rd-footer{display:flex;justify-content:space-between;border-top:1px solid {$red};margin-top:auto;padding-top:2mm;font-size:8.5pt;color:{$grey}}
.rd-cover{justify-content:center;align-items:center;text-align:center;border-top:8mm solid {$red}}
.rd-cover h1{font-size:30pt;margin:6mm 0 2mm}
.rd-cover-rule{width:60mm;border-top:2px solid {$red};margin-top:8mm}
.rd-cover-sub{font-size:13pt;color:{$grey};margin:0;max-width:220mm}
.rd-logo-big{height:30mm}
@media print{.rd-body{background:#FFFFFF}.rd-toolbar{display:none}.rd-sheet{margin:0;box-shadow:none;min-height:210mm}}
@media screen{.rd-table-wrap{overflow-x:auto}}
@media screen and (max-width:1150px){.rd-sheet{width:auto;min-height:0;margin:8px;padding:16px}}
CSS
            .$this->logoCss();
    }
}
