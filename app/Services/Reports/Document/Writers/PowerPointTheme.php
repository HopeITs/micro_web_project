<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

/** The theme PowerPoint requires: brand colours and fonts, with the plainest allowed fill, line and effect styles. */
final class PowerPointTheme
{
    public static function xml(): string
    {
        $colour = fn (string $name, string $value) => '<a:'.$name.'><a:srgbClr val="'.$value.'"/></a:'.$name.'>';
        $colours = $colour('dk1', '000000').$colour('lt1', Brand::WHITE).$colour('dk2', Brand::INK).$colour('lt2', Brand::PANEL);
        foreach (range(1, 6) as $i) {
            $colours .= $colour('accent'.$i, Brand::PALETTE[$i - 1]);
        }
        $colours .= $colour('hlink', Brand::RED).$colour('folHlink', '7A1418');

        $font = '<a:latin typeface="'.Brand::FONT.'" pitchFamily="34" charset="0"/><a:ea typeface=""/><a:cs typeface="'.Brand::FONT.'" pitchFamily="34" charset="0"/>';
        $fill = '<a:solidFill><a:schemeClr val="phClr"/></a:solidFill>';
        $line = '<a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>';
        $effect = '<a:effectStyle><a:effectLst/></a:effectStyle>';

        return Xml::DECLARATION.'<a:theme xmlns:a="'.Xml::NS_A.'" name="Report"><a:themeElements>'
            .'<a:clrScheme name="Report">'.$colours.'</a:clrScheme>'
            .'<a:fontScheme name="Report"><a:majorFont>'.$font.'</a:majorFont><a:minorFont>'.$font.'</a:minorFont></a:fontScheme>'
            .'<a:fmtScheme name="Report"><a:fillStyleLst>'.str_repeat($fill, 3).'</a:fillStyleLst><a:lnStyleLst>'.str_repeat($line, 3).'</a:lnStyleLst>'
            .'<a:effectStyleLst>'.str_repeat($effect, 3).'</a:effectStyleLst><a:bgFillStyleLst>'.str_repeat($fill, 3).'</a:bgFillStyleLst></a:fmtScheme>'
            .'</a:themeElements></a:theme>';
    }
}
