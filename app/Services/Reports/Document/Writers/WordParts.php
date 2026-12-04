<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

/** The fixed parts of the Word report: styles, settings, the font table (with the Arial fallback) and the bullet list. */
final class WordParts
{
    public static function styles(): string
    {
        $style = function (string $id, string $name, string $paragraph, string $run) {
            return '<w:style w:type="paragraph" w:styleId="'.$id.'"><w:name w:val="'.$name.'"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
                .'<w:pPr>'.$paragraph.'</w:pPr><w:rPr>'.$run.'</w:rPr></w:style>';
        };
        $run = fn (int $size, string $colour, bool $bold = false) => ($bold ? '<w:b/><w:bCs/>' : '').'<w:color w:val="'.$colour.'"/><w:sz w:val="'.($size * 2).'"/><w:szCs w:val="'.($size * 2).'"/>';
        $font = Brand::FONT;

        return Xml::DECLARATION.'<w:styles xmlns:w="'.Xml::NS_W.'">'
            .'<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="'.$font.'" w:eastAsia="'.Brand::FALLBACK.'" w:hAnsi="'.$font.'" w:cs="'.$font.'"/>'
            .'<w:color w:val="'.Brand::INK.'"/><w:sz w:val="22"/><w:szCs w:val="22"/><w:lang w:val="en-US" w:eastAsia="en-US" w:bidi="ar-SY"/></w:rPr></w:rPrDefault>'
            .'<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="252" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            .'<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            .$style('Title', 'Title', '<w:spacing w:before="480" w:after="240"/><w:jc w:val="center"/>', $run(32, Brand::INK, true))
            .$style('Subtitle', 'Subtitle', '<w:spacing w:before="240"/><w:jc w:val="center"/>', $run(16, Brand::GREY))
            .$style('Heading1', 'heading 1', '<w:keepNext/><w:pBdr><w:bottom w:val="single" w:sz="8" w:space="4" w:color="'.Brand::RED.'"/></w:pBdr><w:spacing w:after="200"/><w:outlineLvl w:val="0"/>', $run(18, Brand::INK, true))
            .$style('Heading2', 'heading 2', '<w:keepNext/><w:pBdr><w:bottom w:val="single" w:sz="24" w:space="2" w:color="'.Brand::RED.'"/></w:pBdr><w:shd w:val="clear" w:color="auto" w:fill="'.Brand::PANEL.'"/><w:spacing w:before="160" w:after="200"/><w:jc w:val="center"/><w:outlineLvl w:val="1"/>', $run(20, Brand::INK, true))
            .$style('SubHeading', 'Sub Heading', '<w:keepNext/><w:spacing w:before="200" w:after="80"/><w:outlineLvl w:val="2"/>', $run(13, Brand::INK, true))
            .$style('Caption', 'caption', '<w:keepNext/><w:spacing w:before="120" w:after="80"/>', $run(12, Brand::INK, true))
            .$style('Note', 'Report Note', '', '<w:i/><w:iCs/>'.$run(9, Brand::GREY))
            .$style('TableText', 'Table Text', '<w:spacing w:after="0" w:line="240" w:lineRule="auto"/>', '<w:sz w:val="19"/><w:szCs w:val="19"/>')
            .'</w:styles>';
    }

    public static function settings(): string
    {
        return Xml::DECLARATION.'<w:settings xmlns:w="'.Xml::NS_W.'"><w:defaultTabStop w:val="720"/><w:characterSpacingControl w:val="doNotCompress"/>'
            .'<w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat>'
            .'<w:themeFontLang w:val="en-US" w:bidi="ar-SY"/></w:settings>';
    }

    public static function fontTable(): string
    {
        $font = fn (string $name, string $alternative) => '<w:font w:name="'.$name.'">'.($alternative === '' ? '' : '<w:altName w:val="'.$alternative.'"/>')
            .'<w:charset w:val="00"/><w:family w:val="swiss"/><w:pitch w:val="variable"/></w:font>';

        return Xml::DECLARATION.'<w:fonts xmlns:w="'.Xml::NS_W.'">'.$font(Brand::FONT, Brand::FALLBACK).$font(Brand::FALLBACK, '').'</w:fonts>';
    }

    public static function numbering(): string
    {
        return Xml::DECLARATION.'<w:numbering xmlns:w="'.Xml::NS_W.'"><w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="singleLevel"/>'
            .'<w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="•"/><w:lvlJc w:val="left"/>'
            .'<w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/><w:color w:val="'.Brand::RED.'"/></w:rPr></w:lvl>'
            .'</w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>';
    }
}
