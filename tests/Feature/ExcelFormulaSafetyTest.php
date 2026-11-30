<?php

namespace Tests\Feature;

use App\Services\Reports\TableExport;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use Tests\TestCase;
use ZipArchive;

/** A stored text that begins like a formula stays text in every Excel download: headings, rows and the definitions sheet. */
class ExcelFormulaSafetyTest extends TestCase
{
    public function test_no_value_becomes_a_formula(): void
    {
        $text = '=HYPERLINK("http://example.test","x")';
        $export = app(TableExport::class);
        $this->assertNotInstanceOf(FormulaCell::class, $export->cell($text, false));
        $this->assertNotInstanceOf(FormulaCell::class, $export->cell('=1+1', true));

        ob_start();
        $export->stream('xlsx', 'safety', [$text], [[$text]], definitions: [[$text, $text]])->sendContent();
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, (string) ob_get_clean());

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $sheets = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_starts_with($zip->getNameIndex($i), 'xl/worksheets/')) {
                $sheets .= $zip->getFromIndex($i);
            }
        }
        $zip->close();
        @unlink($file);

        $this->assertStringContainsString('HYPERLINK', $sheets, 'the text is in the workbook');
        $this->assertStringNotContainsString('<f>', $sheets, 'and no cell is a formula');
    }
}
