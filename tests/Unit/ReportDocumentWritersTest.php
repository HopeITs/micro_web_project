<?php

namespace Tests\Unit;

use App\Services\Reports\Document\Elements\Section;
use App\Services\Reports\Document\InvalidReportDocument;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\Document\Writers\ExcelWriter;
use App\Services\Reports\Document\Writers\PowerPointWriter;
use App\Services\Reports\Document\Writers\ReportWriter;
use App\Services\Reports\Document\Writers\SlidePlanner;
use App\Services\Reports\Document\Writers\WordWriter;
use DOMDocument;
use DOMXPath;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;
use ZipArchive;

/** The PowerPoint, Word and Excel files of a report document: well-formed, complete packages with the right values. */
class ReportDocumentWritersTest extends TestCase
{
    private const HOSTILE = '<w:p>&amp; "x" \'y\' ]]> _x0041_';

    private const NAMESPACES = [
        'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
        'c' => 'http://schemas.openxmlformats.org/drawingml/2006/chart',
        'p' => 'http://schemas.openxmlformats.org/presentationml/2006/main',
        'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
        'w' => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        's' => 'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
        'rel' => 'http://schemas.openxmlformats.org/package/2006/relationships',
        'ct' => 'http://schemas.openxmlformats.org/package/2006/content-types',
    ];

    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    private function document(string $locale): ReportDocument
    {
        $ar = $locale === 'ar';
        $word = fn (string $arabic, string $english) => $ar ? $arabic : $english;
        $rows = [];
        for ($i = 1; $i <= 60; $i++) {
            $rows[] = [$word('نوع ', 'Type ').$i, $i, $i * 1.5];
        }

        return ReportDocument::fromArray([
            'title' => $word('تقرير تجريبي ', 'Sample report ').self::HOSTILE,
            'subtitle' => $word('بيانات مخترعة', 'Invented data'),
            'locale' => $locale,
            'pages' => [
                ['type' => 'cover', 'title' => $word('الغلاف', 'Cover')],
                ['type' => 'contents'],
                ['type' => 'page', 'title' => $word('الأولى', 'First'), 'elements' => [
                    ['type' => 'section', 'title' => $word('القسم الأول', 'Section one')],
                    ['type' => 'cards', 'cards' => [['value' => 1250, 'label' => $word('عدد', 'Count'), 'format' => 'integer']]],
                    ['type' => 'text', 'paragraphs' => [$word('فقرة عن Hope Center هنا', 'A paragraph ').self::HOSTILE], 'bullets' => [$word('نقطة', 'Point')]],
                    ['type' => 'note', 'text' => '=HYPERLINK("x")'],
                ]],
                ['type' => 'page', 'title' => $word('الرسوم', 'Charts'), 'elements' => [
                    ['type' => 'chart', 'kind' => 'bar', 'title' => $word('أعمدة', 'Columns'), 'categories' => ['=1+2', self::HOSTILE, $word('ثالث', 'Third')],
                        'series' => [['name' => '@one', 'values' => [10, null, -2.5]], ['name' => $word('ثانية', 'Two'), 'values' => [1, 2, 3]]]],
                    ['type' => 'chart', 'kind' => 'hbar', 'categories' => ['A', 'B'], 'series' => [['name' => 'H', 'values' => [4, 5]]]],
                    ['type' => 'chart', 'kind' => 'pie', 'categories' => ['A', 'B'], 'format' => 'integer', 'series' => [['name' => 'P', 'values' => [7, 3]]]],
                ]],
                ['type' => 'page', 'title' => $word('الجداول', 'Tables'), 'elements' => [
                    ['type' => 'section', 'title' => $word('القسم الثاني', 'Section two')],
                    ['type' => 'table', 'title' => $word('طويل', 'Long: a/very [long] title * with ? forbidden characters'), 'headers' => [$word('النوع', 'Type'), $word('العدد', 'Count'), $word('النسبة', 'Share')],
                        'formats' => ['auto', 'integer', 'percent'], 'rows' => $rows, 'total' => [$word('الإجمالي', 'Total'), 1830, 100]],
                    ['type' => 'table', 'headers' => ['T', 'V'], 'rows' => [['=cmd', -5], [self::HOSTILE, null]]],
                    ['type' => 'table', 'headers' => ['Empty', 'Table'], 'rows' => []],
                ]],
            ],
        ]);
    }

    /** @return array<string, string> part name => bytes */
    private function unzip(string $bytes): array
    {
        $this->temporary[] = $path = tempnam(sys_get_temp_dir(), 'rdt');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS) === true);
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $parts[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();

        return $parts;
    }

    private function xpath(string $xml, string $part = ''): DOMXPath
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        $error = libxml_get_last_error();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->assertTrue($loaded, $part.' is not well-formed: '.($error ? $error->message : ''));
        $xpath = new DOMXPath($dom);
        foreach (self::NAMESPACES as $prefix => $namespace) {
            $xpath->registerNamespace($prefix, $namespace);
        }

        return $xpath;
    }

    /** @return list<string> */
    private function values(DOMXPath $xpath, string $query): array
    {
        $values = [];
        foreach ($xpath->query($query) as $node) {
            $values[] = $node->nodeValue;
        }

        return $values;
    }

    private function resolve(string $source, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return substr($target, 1);
        }
        $path = $source === '' || ! str_contains($source, '/') ? [] : explode('/', dirname($source));
        foreach (explode('/', $target) as $step) {
            $step === '..' ? array_pop($path) : $path[] = $step;
        }

        return implode('/', $path);
    }

    /** Every XML part parses; content types and relationships are complete, point at real parts and match the references. */
    private function assertSoundPackage(array $parts): void
    {
        $types = $this->xpath($parts['[Content_Types].xml'], '[Content_Types].xml');
        $defaults = $this->values($types, '//ct:Default/@Extension');
        $overrides = array_map(fn (string $name) => ltrim($name, '/'), $this->values($types, '//ct:Override/@PartName'));
        $this->assertSame([], array_values(array_diff($overrides, array_keys($parts))), 'content types for missing parts');
        $this->assertSame(count($overrides), count(array_unique($overrides)));

        $related = [];
        foreach ($parts as $name => $bytes) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $this->assertTrue(in_array($extension, $defaults, true) || in_array($name, $overrides, true), 'no content type: '.$name);
            if (in_array($extension, ['xml', 'rels', 'vml'], true)) {
                $this->xpath($bytes, $name);
            }
            if ($extension === 'xlsx') {
                $this->assertSoundPackage($this->unzip($bytes));
            }
            if ($extension !== 'rels') {
                continue;
            }
            $source = preg_replace('#_rels/([^/]*)\.rels$#', '$1', $name);
            if ($source !== '') {
                $this->assertArrayHasKey($source, $parts, 'relationships of a missing part: '.$name);
            }
            $xpath = $this->xpath($bytes);
            $ids = $this->values($xpath, '//rel:Relationship/@Id');
            $this->assertSame(count($ids), count(array_unique($ids)), $name);
            foreach ($xpath->query('//rel:Relationship[not(@TargetMode="External")]') as $relation) {
                $target = $this->resolve($source, $relation->getAttribute('Target'));
                $this->assertArrayHasKey($target, $parts, $name.' points at a missing part');
                $related[] = $target;
            }
        }
        foreach ($parts as $name => $bytes) {
            if (! str_ends_with($name, '.xml') || $name === '[Content_Types].xml') {
                continue;
            }
            $references = $this->values($this->xpath($bytes), '//@r:id | //@r:embed');
            if ($references === []) {
                continue;
            }
            $rels = (str_contains($name, '/') ? dirname($name).'/' : '').'_rels/'.basename($name).'.rels';
            $this->assertArrayHasKey($rels, $parts, $name.' has references but no relationships');
            $this->assertSame([], array_values(array_diff($references, $this->values($this->xpath($parts[$rels]), '//rel:Relationship/@Id'))), $name);
        }
    }

    /** @return array<string, string> */
    private function package(ReportWriter $writer, string $locale): array
    {
        $parts = $this->unzip($writer->toString($this->document($locale)));
        $this->assertSoundPackage($parts);
        // Everything the package holds is reachable: no stray parts. (openspout writes its own packages.)
        if (! $writer instanceof ExcelWriter) {
            $targets = [];
            foreach ($parts as $name => $bytes) {
                if (str_ends_with($name, '.rels')) {
                    $source = preg_replace('#_rels/([^/]*)\.rels$#', '$1', $name);
                    foreach ($this->values($this->xpath($bytes), '//rel:Relationship/@Target') as $target) {
                        $targets[] = $this->resolve($source, $target);
                    }
                }
            }
            $loose = array_filter(array_keys($parts), fn (string $name) => $name !== '[Content_Types].xml' && ! str_ends_with($name, '.rels') && ! in_array($name, $targets, true));
            $this->assertSame([], array_values($loose));
        }

        return $parts;
    }

    private function assertNativeCharts(array $parts, string $root, bool $rtl): void
    {
        $this->assertCount(3, preg_grep('#^'.$root.'/charts/chart\d+\.xml$#', array_keys($parts)));
        $bar = $this->xpath($parts[$root.'/charts/chart1.xml']);
        $this->assertSame(['col'], $this->values($bar, '//c:barChart/c:barDir/@val'));
        $this->assertSame([$rtl ? 'maxMin' : 'minMax'], $this->values($bar, '//c:catAx/c:scaling/c:orientation/@val'));
        $this->assertSame([$rtl ? 'r' : 'l'], $this->values($bar, '//c:valAx/c:axPos/@val'));
        $this->assertSame(["'=1+2", self::HOSTILE, $rtl ? 'ثالث' : 'Third'], $this->values($bar, '(//c:ser)[1]/c:cat//c:v'));
        // A missing value is a gap, not a zero.
        $this->assertSame(['10', '-2.5'], $this->values($bar, '(//c:ser)[1]/c:val//c:v'));
        $this->assertSame(['0', '2'], $this->values($bar, '(//c:ser)[1]/c:val//c:pt/@idx'));
        $this->assertSame(['1', '2', '3'], $this->values($bar, '(//c:ser)[2]/c:val//c:v'));
        $this->assertSame(['Sheet1!$C$2:$C$4'], $this->values($bar, '(//c:ser)[2]/c:val//c:f'));
        $this->assertSame([$rtl ? '1' : '0'], array_values(array_unique($this->values($bar, '//a:pPr/@rtl'))));
        $this->assertCount(1, $this->values($bar, '//c:externalData/@r:id'));

        $horizontal = $this->xpath($parts[$root.'/charts/chart2.xml']);
        $this->assertSame(['bar'], $this->values($horizontal, '//c:barChart/c:barDir/@val'));
        $this->assertSame(['maxMin'], $this->values($horizontal, '//c:catAx/c:scaling/c:orientation/@val'));
        $this->assertSame([$rtl ? 'r' : 'l'], $this->values($horizontal, '//c:catAx/c:axPos/@val'));
        $this->assertSame([$rtl ? 'maxMin' : 'minMax'], $this->values($horizontal, '//c:valAx/c:scaling/c:orientation/@val'));

        $pie = $this->xpath($parts[$root.'/charts/chart3.xml']);
        $this->assertSame(['7', '3'], $this->values($pie, '//c:pieChart/c:ser/c:val//c:v'));
        $this->assertSame([$rtl ? 'l' : 'r'], $this->values($pie, '//c:legendPos/@val'));

        // "Edit data" opens a workbook holding the same figures as the chart's cache.
        $sheet = $this->unzip($parts[$root.'/embeddings/Microsoft_Excel_Worksheet1.xlsx']);
        $this->assertStringContainsString('name="Sheet1"', $sheet['xl/workbook.xml']);
        $data = $this->xpath($sheet['xl/worksheets/sheet1.xml']);
        $this->assertSame(["'@one"], $this->values($data, '//s:c[@r="B1"]//s:t'));
        $this->assertSame(["'=1+2"], $this->values($data, '//s:c[@r="A2"]//s:t'));
        $this->assertSame(['10'], $this->values($data, '//s:c[@r="B2"]/s:v'));
        $this->assertSame([], $this->values($data, '//s:c[@r="B3"]/s:v'));
        $this->assertSame(['-2.5'], $this->values($data, '//s:c[@r="B4"]/s:v'));
        $this->assertSame(['3'], $this->values($data, '//s:c[@r="C4"]/s:v'));
        $this->assertSame([], $this->values($data, '//s:f'));
    }

    public function test_powerpoint_arabic_and_english(): void
    {
        foreach (['ar' => true, 'en' => false] as $locale => $rtl) {
            $parts = $this->package(new PowerPointWriter, $locale);
            $this->assertNativeCharts($parts, 'ppt', $rtl);
            $presentation = $this->xpath($parts['ppt/presentation.xml']);
            $this->assertSame([$rtl ? '1' : '0'], $this->values($presentation, '/p:presentation/@rtl'));
            $this->assertSame(['12192000'], $this->values($presentation, '//p:sldSz/@cx'));
            $this->assertSame(['6858000'], $this->values($presentation, '//p:sldSz/@cy'));

            $slides = preg_grep('#^ppt/slides/slide\d+\.xml$#', array_keys($parts));
            $this->assertCount(count($slides), $this->values($presentation, '//p:sldId/@id'));
            $this->assertCount(count(SlidePlanner::plan($this->document($locale))), $slides);

            $data = $headers = $totals = 0;
            foreach ($slides as $name) {
                $slide = $this->xpath($parts[$name]);
                $ids = $this->values($slide, '//p:cNvPr/@id');
                $this->assertSame(count($ids), count(array_unique($ids)), $name);
                foreach ($slide->query('//a:tbl') as $table) {
                    $this->assertSame($rtl ? '1' : '0', $slide->query('a:tblPr', $table)->item(0)->getAttribute('rtl'));
                }
                // Arabic text is never left-to-right.
                foreach ($slide->query('//a:p[.//a:t]') as $paragraph) {
                    if (preg_match('/\p{Arabic}/u', $paragraph->textContent)) {
                        $this->assertSame('1', $slide->query('a:pPr', $paragraph)->item(0)->getAttribute('rtl'), $paragraph->textContent);
                    }
                    if (! $rtl) {
                        $this->assertNotSame('1', $slide->query('a:pPr', $paragraph)->item(0)->getAttribute('rtl'));
                    }
                }
                $first = $this->values($slide, '//a:tbl/a:tr/a:tc[1]');
                $data += count(preg_grep($rtl ? '/^نوع \d+$/u' : '/^Type \d+$/', $first));
                $headers += count(array_keys($first, $rtl ? 'النوع' : 'Type', true));
                $totals += count(array_keys($first, $rtl ? 'الإجمالي' : 'Total', true));
            }
            // The long table runs over several slides: every row once, the header on each, the total once.
            $this->assertSame(60, $data);
            $this->assertGreaterThan(3, $headers);
            $this->assertSame(1, $totals);

            $all = implode('', array_map(fn (string $name) => $this->xpath($parts[$name])->document->textContent, $slides));
            $this->assertStringContainsString(self::HOSTILE, $all);
            $this->assertStringContainsString($rtl ? 'الجداول (تتمة)' : 'Tables (continued)', $all);
            $this->assertStringContainsString('typeface="Somar Sans"', $parts['ppt/slides/slide3.xml']);
            $this->assertArrayHasKey('ppt/media/logo.png', $parts);
            if ($rtl) {
                // A Latin name inside Arabic text is its own English run.
                $this->assertContains('Hope Center', $this->values($this->xpath($parts['ppt/slides/slide3.xml']), '//a:r[a:rPr/@lang="en-US"]/a:t'));
            }
        }
    }

    public function test_slides_stay_inside_the_page_and_the_contents_point_at_the_sections(): void
    {
        $slides = SlidePlanner::plan($this->document('en'));
        $sections = [];
        foreach ($slides as $n => $slide) {
            foreach ($slide['blocks'] as $block) {
                $this->assertGreaterThanOrEqual(SlidePlanner::TOP, $block['y']);
                $this->assertLessThanOrEqual(SlidePlanner::BOTTOM, $block['y'] + $block['h'], 'slide '.($n + 1));
                if ($block['element'] instanceof Section) {
                    $sections[] = $n + 1;
                }
            }
        }
        $this->assertSame($sections, array_column($slides[1]['entries'], 'number'));
    }

    public function test_a_presentation_that_would_be_too_long_is_refused(): void
    {
        $table = ['type' => 'table', 'headers' => ['A'], 'rows' => array_fill(0, 2000, [1])];
        $document = ReportDocument::fromArray(['title' => 'x', 'locale' => 'en', 'pages' => [['type' => 'page', 'title' => 'p', 'elements' => array_fill(0, 12, $table)]]]);
        $this->expectException(InvalidReportDocument::class);
        (new PowerPointWriter)->toString($document);
    }

    public function test_word_arabic_and_english(): void
    {
        foreach (['ar' => true, 'en' => false] as $locale => $rtl) {
            $parts = $this->package(new WordWriter, $locale);
            $this->assertNativeCharts($parts, 'word', $rtl);
            $document = $this->xpath($parts['word/document.xml']);
            $this->assertSame(['16838'], $this->values($document, '//w:sectPr/w:pgSz/@w:w'));
            $this->assertSame(['landscape'], $this->values($document, '//w:sectPr/w:pgSz/@w:orient'));
            $this->assertSame($rtl ? 1 : 0, $document->query('//w:sectPr/w:bidi')->length);
            $this->assertSame(1, $document->query('//w:sectPr/w:titlePg')->length);
            $tables = $document->query('//w:tbl')->length;
            $this->assertSame($rtl ? $tables : 0, $document->query('//w:tbl/w:tblPr/w:bidiVisual')->length);
            foreach ($document->query('//w:p[.//w:t]') as $paragraph) {
                if (preg_match('/\p{Arabic}/u', $paragraph->textContent)) {
                    $this->assertSame(1, $document->query('w:pPr/w:bidi', $paragraph)->length, $paragraph->textContent);
                }
            }
            if (! $rtl) {
                $this->assertSame(0, $document->query('//w:bidi | //w:rtl')->length);
            }
            // One header row per table that repeats, 60 rows in the long table, and the total after them.
            $this->assertSame(4, $document->query('//w:trPr/w:tblHeader')->length);
            $cells = $this->values($document, '//w:tbl/w:tr/w:tc[1]');
            $this->assertCount(60, preg_grep($rtl ? '/^نوع \d+$/u' : '/^Type \d+$/', $cells));
            $this->assertContains('=cmd', $cells);
            $this->assertStringContainsString(self::HOSTILE, $document->document->textContent);
            $this->assertStringContainsString('1,830', $document->document->textContent);

            // The contents lines point at bookmarks that exist.
            $bookmarks = $this->values($document, '//w:bookmarkStart/@w:name');
            $this->assertSame(['_Report1', '_Report2'], $bookmarks);
            $this->assertSame($bookmarks, $this->values($document, '//w:hyperlink/@w:anchor'));
            $this->assertCount(2, preg_grep('/PAGEREF _Report\d/', $this->values($document, '//w:instrText')));

            $drawings = $this->values($document, '//*[local-name()="docPr"]/@id');
            $header = $this->xpath($parts['word/header1.xml']);
            $drawings = [...$drawings, ...$this->values($header, '//*[local-name()="docPr"]/@id')];
            $this->assertSame(count($drawings), count(array_unique($drawings)));
            $this->assertStringContainsString(self::HOSTILE, $header->document->textContent);
            $footer = $this->xpath($parts['word/footer1.xml']);
            $this->assertSame([' PAGE '], $this->values($footer, '//w:fldSimple/@w:instr'));
            $this->assertStringContainsString($rtl ? 'بيانات مخترعة' : 'Invented data', $footer->document->textContent);
            $this->assertStringContainsString('<w:altName w:val="Arial"/>', $parts['word/fontTable.xml']);
        }
    }

    public function test_excel_arabic_and_english(): void
    {
        foreach (['ar' => true, 'en' => false] as $locale => $rtl) {
            $bytes = (new ExcelWriter)->toString($this->document($locale));
            $parts = $this->unzip($bytes);
            $this->assertSoundPackage($parts);
            // Contents, three charts, three tables.
            $sheets = preg_grep('#^xl/worksheets/sheet\d+\.xml$#', array_keys($parts));
            $this->assertCount(7, $sheets);
            foreach ($sheets as $name) {
                $sheet = $this->xpath($parts[$name]);
                $this->assertSame([$rtl ? 'true' : 'false'], $this->values($sheet, '//s:sheetView/@rightToLeft'));
                $this->assertSame([], $this->values($sheet, '//s:f'), 'a formula in '.$name);
            }
            $this->assertStringContainsString('0.0&quot;%&quot;', $parts['xl/styles.xml']);

            $this->temporary[] = $path = tempnam(sys_get_temp_dir(), 'rdx');
            file_put_contents($path, $bytes);
            $reader = new Reader;
            $reader->open($path);
            $read = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
                $read[$sheet->getName()] = $rows;
            }
            $reader->close();
            $names = array_keys($read);
            $this->assertSame($rtl ? 'المحتويات' : 'Contents', $names[0]);
            foreach ($names as $name) {
                $this->assertLessThanOrEqual(31, mb_strlen($name));
                $this->assertDoesNotMatchRegularExpression('#[\[\]:*?/\\\\]#', $name);
            }
            $contents = $read[$names[0]];
            $this->assertCount(3 + 6, $contents);
            $this->assertSame(array_slice($names, 1), array_column(array_slice($contents, 3), 1));

            $chart = $read[$names[1]];
            $this->assertSame([$rtl ? 'الفئة' : 'Category', "'@one", $rtl ? 'ثانية' : 'Two'], $chart[1]);
            $this->assertSame(["'=1+2", 10, 1], $chart[2]);
            $this->assertSame(self::HOSTILE, $chart[3][0]);
            $this->assertSame(-2.5, $chart[4][1]);

            $long = $read[$names[4]];
            $this->assertCount(2 + 60 + 1, $long);
            $this->assertSame([$rtl ? 'نوع 3' : 'Type 3', 3, 4.5], $long[4]);
            $this->assertSame([$rtl ? 'الإجمالي' : 'Total', 1830, 100], $long[62]);
            $this->assertSame(["'=cmd", -5], $read[$names[5]][2]);
            $this->assertCount(2, $read[$names[6]]);
        }
    }

    public function test_files_are_built_without_a_logo_and_can_be_saved(): void
    {
        $this->app->usePublicPath(sys_get_temp_dir().'/no-such-public-folder');
        foreach ([new PowerPointWriter, new WordWriter] as $writer) {
            $parts = $this->package($writer, 'en');
            $this->assertSame([], preg_grep('#/media/#', array_keys($parts)));
        }
        $this->temporary[] = $path = tempnam(sys_get_temp_dir(), 'rds');
        $writer = new ExcelWriter;
        $writer->save($this->document('en'), $path);
        $this->assertSame('xlsx', $writer->extension());
        $this->assertStringStartsWith('PK', file_get_contents($path));
    }
}
