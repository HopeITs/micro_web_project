<?php

namespace Tests\Unit;

use App\Services\Ask\PlainAsk;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** X7 T11b: the local "ask in words" of the lists with their own query (labels, tabs, cities, periods, leftovers). */
class PlainAskTest extends TestCase
{
    private function ask(string $q, ?array $filters = null): array
    {
        $filters ??= [
            'status' => ['label' => 'Status', 'options' => ['pending' => 'Pending review', 'approved' => 'Approved', 'rejected' => 'Rejected']],
            'kind' => ['label' => 'النوع', 'options' => ['a' => 'عقود', 'b' => 'الفواتير الشهرية', 'c' => 'تقارير']],
            'date' => ['label' => 'Date', 'type' => 'date'],
        ];

        return (new PlainAsk)->read($q, $filters, ['open' => 'Open items', 'closed' => 'مغلقة'], ['1' => ['حلب · ALP', 'حلب', 'Aleppo', 'ALP'], '2' => ['دمشق · DAM', 'دمشق', 'Damascus', 'DAM']], CarbonImmutable::parse('2026-12-04'));
    }

    public function test_english_label_plural_and_leftover(): void
    {
        $r = $this->ask('show approved and rejected ahmed');
        $this->assertSame(['status' => ['approved', 'rejected']], $r['picks']);
        $this->assertSame('ahmed', $r['left']);
        $this->assertTrue($r['understood']);
    }

    public function test_arabic_folding_article_and_plural(): void
    {
        $this->assertSame(['kind' => ['a']], $this->ask('العقود')['picks']);
        $this->assertSame(['kind' => ['c']], $this->ask('اعرض التقارير')['picks']);
        $this->assertSame(['kind' => ['b']], $this->ask('فواتير')['picks']);
    }

    public function test_one_distinctive_word_of_a_longer_label(): void
    {
        $this->assertSame(['status' => ['pending']], $this->ask('pending')['picks']);
    }

    public function test_tab_and_cities_by_name_code_and_other_language(): void
    {
        $r = $this->ask('مغلقة في Damascus و ALP');
        $this->assertSame('closed', $r['tab']);
        $this->assertEqualsCanonicalizing(['1', '2'], $r['cities']);
        $this->assertSame('', $r['left']);
        $this->assertSame('1', $this->ask('حلب')['cities'][0]);
        $this->assertSame(['2'], $this->ask('dam')['cities']);
    }

    public function test_year_month_relative_and_explicit_dates(): void
    {
        $this->assertSame(['2025-01-01', '2025-12-31'], $this->ask('2025')['dates']['date']);
        $this->assertSame(['2025-03-01', '2025-03-31'], $this->ask('آذار 2025')['dates']['date']);
        $this->assertSame(['2026-03-01', '2026-03-31'], $this->ask('March')['dates']['date']);
        $this->assertSame(['2026-12-01', '2026-12-31'], $this->ask('هذا الشهر')['dates']['date']);
        $this->assertSame(['2025-01-01', '2025-12-31'], $this->ask('last year')['dates']['date']);
        $this->assertSame(['2025-03-01', '2025-04-30'], $this->ask('from 2025-03-01 to 2025-04-30')['dates']['date']);
        $this->assertSame(['2025-03-01', '2025-04-30'], $this->ask('من 1/3/2025 الى 30/4/2025')['dates']['date']);
        $this->assertSame(['2026-11-05', '2026-12-04'], $this->ask('last 30 days')['dates']['date']);
    }

    public function test_dates_are_left_alone_when_the_list_has_no_date_filter(): void
    {
        $r = $this->ask('approved 2025', ['status' => ['label' => 'Status', 'options' => ['approved' => 'Approved']]]);
        $this->assertSame([], $r['dates']);
        $this->assertSame('2025', $r['left']);
    }

    public function test_nothing_known_changes_nothing_and_keeps_the_question(): void
    {
        $r = $this->ask('show the Zebra files');
        $this->assertFalse($r['understood']);
        $this->assertSame('show the Zebra files', $r['left']);
        $this->assertSame([], $r['picks']);
        $this->assertNull($r['tab']);
    }

    public function test_only_offered_choices_can_be_named(): void
    {
        $r = $this->ask('Homs approved', ['status' => ['label' => 'Status', 'options' => ['approved' => 'Approved']]]);
        $this->assertSame([], $r['cities']);
        $this->assertSame('Homs', $r['left']);
    }
}
