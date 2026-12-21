<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Writers\Brand;

/**
 * X6.3 R3a: a report chart as inline SVG drawn on the server, so the screen preview and the printed page are the same picture and no
 * script or outside file is needed. Bars ("bar"), horizontal bars ("hbar") and pies, in the report's colours; right to left in Arabic
 * (the first category on the right, the labels of horizontal bars on the right).
 */
final class SvgChart
{
    private const WIDTH = 960;

    private const FONT = "'Somar Sans', Tahoma, Arial, sans-serif";

    public static function render(Chart $chart, bool $rtl): string
    {
        $values = array_merge(...array_map(fn ($s) => $s->values, $chart->series));
        if (array_filter($values, fn ($v) => $v !== null && $v != 0) === []) {
            return '';
        }

        return match ($chart->kind) {
            'pie' => self::pie($chart, $rtl),
            'hbar' => self::hbar($chart, $rtl),
            default => self::bar($chart, $rtl),
        };
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_XML1, 'UTF-8');
    }

    private static function color(int $i): string
    {
        return '#'.Brand::PALETTE[$i % count(Brand::PALETTE)];
    }

    private static function short(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    private static function open(int $height, string $title): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" class="rd-svg" viewBox="0 0 '.self::WIDTH.' '.$height.'" role="img" aria-label="'.self::e($title).'"'
            .' font-family="'.self::e(self::FONT).'" font-size="13">';
    }

    /** A round upper bound for the value axis (1, 2, 2.5 or 5 times a power of ten). */
    private static function niceMax(float $max): float
    {
        if ($max <= 0) {
            return 1.0;
        }
        $power = 10 ** floor(log10($max));
        foreach ([1, 2, 2.5, 5, 10] as $step) {
            if ($max <= $step * $power) {
                return $step * $power;
            }
        }

        return 10 * $power;
    }

    private static function legend(Chart $chart, int $y, bool $rtl): string
    {
        if (count($chart->series) < 2) {
            return '';
        }
        $out = '';
        $x = $rtl ? self::WIDTH - 20 : 20;
        foreach ($chart->series as $i => $series) {
            $name = self::short($series->name, 28);
            $width = 30 + (int) (mb_strlen($name) * 7.5);
            $box = $rtl ? $x - 12 : $x;
            $out .= '<rect x="'.$box.'" y="'.($y - 10).'" width="12" height="12" fill="'.self::color($i).'"/>';
            $out .= '<text x="'.($rtl ? $x - 18 : $x + 18).'" y="'.$y.'" text-anchor="start" direction="'.($rtl ? 'rtl' : 'ltr').'" fill="#231F20">'.self::e($name).'</text>';
            $x += $rtl ? -$width : $width;
        }

        return $out;
    }

    private static function bar(Chart $chart, bool $rtl): string
    {
        $categories = $chart->categories;
        $series = $chart->series;
        $n = count($categories);
        $max = 0.0;
        foreach ($series as $s) {
            foreach ($s->values as $v) {
                $max = max($max, (float) ($v ?? 0));
            }
        }
        $top = self::niceMax($max);
        $legend = count($series) > 1 ? 30 : 0;
        $height = 360 + $legend;
        $left = $rtl ? 20 : 70;
        $right = $rtl ? 70 : 20;
        $plotTop = 20 + $legend;
        $plotBottom = $height - 70;
        $plotWidth = self::WIDTH - $left - $right;
        $band = $plotWidth / max(1, $n);
        $barWidth = min(48, ($band * 0.75) / count($series));
        $out = self::open($height, (string) $chart->title).self::legend($chart, 18, $rtl);
        for ($t = 0; $t <= 4; $t++) {
            $value = $top * $t / 4;
            $y = $plotBottom - ($plotBottom - $plotTop) * $t / 4;
            $out .= '<line x1="'.$left.'" x2="'.(self::WIDTH - $right).'" y1="'.round($y, 1).'" y2="'.round($y, 1).'" stroke="#D9D9D9" stroke-width="1"/>';
            $out .= '<text x="'.($rtl ? self::WIDTH - $right + 8 : $left - 8).'" y="'.round($y + 4, 1).'" text-anchor="'.($rtl ? 'start' : 'end').'" fill="#6D6E71" font-size="11">'
                .self::e($chart->format->text($value == floor($value) ? (int) $value : $value)).'</text>';
        }
        foreach ($categories as $c => $category) {
            $slot = $rtl ? $n - 1 - $c : $c;
            $center = $left + $band * ($slot + 0.5);
            $start = $center - $barWidth * count($series) / 2;
            foreach ($series as $i => $s) {
                $v = (float) ($s->values[$c] ?? 0);
                $h = ($plotBottom - $plotTop) * ($v / $top);
                $index = $rtl ? count($series) - 1 - $i : $i;
                $x = $start + $index * $barWidth;
                $out .= '<rect x="'.round($x, 1).'" y="'.round($plotBottom - $h, 1).'" width="'.round(max(1, $barWidth - 2), 1).'" height="'.round(max(0, $h), 1).'" fill="'.self::color($i).'"/>';
                if ($s->values[$c] !== null && ($n * count($series)) <= 40) {
                    $out .= '<text x="'.round($x + $barWidth / 2 - 1, 1).'" y="'.round($plotBottom - $h - 5, 1).'" text-anchor="middle" font-size="11" fill="#231F20">'
                        .self::e($chart->format->text($s->values[$c])).'</text>';
                }
            }
            $label = self::short($category, max(6, (int) ($band / 7)));
            $out .= '<text x="'.round($center, 1).'" y="'.($plotBottom + 18).'" text-anchor="middle" fill="#231F20" font-size="12" direction="'.($rtl ? 'rtl' : 'ltr').'">'.self::e($label).'</text>';
        }
        $out .= '<line x1="'.$left.'" x2="'.(self::WIDTH - $right).'" y1="'.$plotBottom.'" y2="'.$plotBottom.'" stroke="#6D6E71" stroke-width="1"/>';

        return $out.'</svg>';
    }

    private static function hbar(Chart $chart, bool $rtl): string
    {
        $categories = $chart->categories;
        $series = $chart->series;
        $max = 0.0;
        foreach ($series as $s) {
            foreach ($s->values as $v) {
                $max = max($max, (float) ($v ?? 0));
            }
        }
        $top = self::niceMax($max);
        $barHeight = count($series) > 1 ? 14 : 20;
        $rowHeight = $barHeight * count($series) + 12;
        $legend = count($series) > 1 ? 30 : 0;
        $height = $legend + 20 + $rowHeight * count($categories) + 10;
        $labelWidth = 240;
        $valueRoom = 100;
        $plotWidth = self::WIDTH - $labelWidth - $valueRoom - 20;
        $out = self::open($height, (string) $chart->title).self::legend($chart, 18, $rtl);
        foreach ($categories as $c => $category) {
            $y0 = $legend + 10 + $rowHeight * $c;
            $out .= '<text x="'.($rtl ? self::WIDTH - 10 : 10).'" y="'.round($y0 + $rowHeight / 2 + 4, 1).'" text-anchor="start" direction="'.($rtl ? 'rtl' : 'ltr').'" fill="#231F20" font-size="12">'
                .self::e(self::short($category, 32)).'</text>';
            foreach ($series as $i => $s) {
                $v = (float) ($s->values[$c] ?? 0);
                $w = $plotWidth * ($v / $top);
                $y = $y0 + 6 + $i * $barHeight;
                $x = $rtl ? self::WIDTH - $labelWidth - $w : $labelWidth;
                $out .= '<rect x="'.round($x, 1).'" y="'.$y.'" width="'.round(max(0, $w), 1).'" height="'.($barHeight - 2).'" fill="'.self::color($i).'"/>';
                if ($s->values[$c] !== null) {
                    $tx = $rtl ? $x - 9 : $x + $w + 9;
                    $out .= '<text x="'.round($tx, 1).'" y="'.($y + ($barHeight - 2) / 2).'" direction="ltr" dominant-baseline="central" text-anchor="'.($rtl ? 'end' : 'start').'" font-size="16" font-weight="700" fill="#231F20">'
                        .self::e($chart->format->text($s->values[$c])).'</text>';
                }
            }
        }
        $axis = $rtl ? self::WIDTH - $labelWidth : $labelWidth;
        $out .= '<line x1="'.$axis.'" x2="'.$axis.'" y1="'.($legend + 6).'" y2="'.($height - 6).'" stroke="#6D6E71" stroke-width="1"/>';

        return $out.'</svg>';
    }

    private static function pie(Chart $chart, bool $rtl): string
    {
        $values = array_map(fn ($v) => max(0.0, (float) ($v ?? 0)), $chart->series[0]->values);
        $total = array_sum($values);
        $rows = count($values);
        $height = max(300, 40 + 26 * $rows);
        $r = 120;
        $cx = $rtl ? self::WIDTH - 40 - $r : 40 + $r;
        $cy = 150;
        $out = self::open($height, (string) $chart->title);
        $angle = -M_PI / 2;
        foreach ($values as $i => $v) {
            if ($v <= 0) {
                continue;
            }
            $share = $v / $total;
            if ($share >= 0.9999) {
                $out .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.$r.'" fill="'.self::color($i).'"/>';

                continue;
            }
            $end = $angle + 2 * M_PI * $share;
            [$x1, $y1] = [$cx + $r * cos($angle), $cy + $r * sin($angle)];
            [$x2, $y2] = [$cx + $r * cos($end), $cy + $r * sin($end)];
            $large = $share > 0.5 ? 1 : 0;
            $out .= '<path d="M '.$cx.' '.$cy.' L '.round($x1, 2).' '.round($y1, 2).' A '.$r.' '.$r.' 0 '.$large.' 1 '.round($x2, 2).' '.round($y2, 2).' Z" fill="'.self::color($i).'" stroke="#FFFFFF" stroke-width="1.5"/>';
            $angle = $end;
        }
        // The legend: colour, category, value and share.
        $lx = $rtl ? $cx - $r - 40 : $cx + $r + 40;
        foreach ($chart->categories as $i => $category) {
            $y = 30 + 26 * $i;
            $box = $rtl ? $lx - 14 : $lx;
            $share = $total > 0 ? $values[$i] / $total * 100 : 0;
            $out .= '<rect x="'.$box.'" y="'.($y - 11).'" width="14" height="14" fill="'.self::color($i).'"/>';
            $text = self::short($category, 40).' — '.$chart->format->text($chart->series[0]->values[$i]).' ('.number_format($share, 1).'%)';
            $out .= '<text x="'.($rtl ? $lx - 22 : $lx + 22).'" y="'.$y.'" text-anchor="start" direction="'.($rtl ? 'rtl' : 'ltr').'" fill="#231F20">'.self::e($text).'</text>';
        }

        return $out.'</svg>';
    }
}
