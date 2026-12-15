<?php

namespace Tests\Unit;

use App\Services\RestoredItems\RestoredItemsWorkbookReview;
use PHPUnit\Framework\TestCase;

class RestoredItemsWorkbookReviewTest extends TestCase
{
    public function test_broadest_union_keeps_conflicts_and_real_duplicate_occurrences(): void
    {
        $headers = ['المدينة', 'رقم المشروع', 'اسم المستفيد', 'المشروع', 'المادة ', 'وصف المادة', 'فئة المادة', 'رقم الفاتورة'];
        $row = ['دمشق', 1000, 'اسم تجريبي', 'مشروع تجريبي', 'كرسي', 'جيد', 'مفروشات', 'A'];
        $changed = $row;
        $changed[7] = 'B';
        $report = (new RestoredItemsWorkbookReview)->candidates([
            'General' => [1 => $headers, 2 => $row, 3 => $row],
            'City' => [1 => $headers, 2 => $changed],
        ]);
        $this->assertSame(2, $report['candidate_count']);
        $this->assertCount(2, $report['candidates'][0]['sources']);
        $this->assertCount(1, $report['candidates'][1]['sources']);
        $this->assertContains('conflicting_values:رقم الفاتورة', $report['candidates'][0]['issues']);
        $this->assertSame('A', $report['candidates'][0]['sources'][0]['cells']['8']['value']);
        $this->assertSame('B', $report['candidates'][0]['sources'][1]['cells']['8']['value']);
    }

    public function test_reference_sheets_and_incomplete_rows_are_accounted_for_without_guessing(): void
    {
        $headers = ['المدينة', 'رقم المشروع', 'اسم المستفيد', 'المشروع', 'المادة', 'وصف المادة', 'فئة المادة', 'تاريخ التسعير'];
        $report = (new RestoredItemsWorkbookReview)->candidates([
            'Materials' => [1 => $headers, 2 => ['دمشق', null, null, null, '.', null, null, 5580000], 3 => []],
            'Lookups' => [1 => ['فئة المادة'], 2 => ['مفروشات']],
        ]);
        $this->assertSame(1, $report['sheets']['Lookups']['reference_rows']);
        $this->assertSame(1, $report['sheets']['Materials']['blank_rows']);
        $this->assertContains('numeric_value_under_date_header:8', $report['candidates'][0]['issues']);
        $this->assertContains('incomplete_material_identity', $report['candidates'][0]['issues']);
        $this->assertContains('quantity_requires_review', $report['candidates'][0]['issues']);
        $this->assertContains('currency_requires_review', $report['candidates'][0]['issues']);
    }
}
