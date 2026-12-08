<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Strength\StrengthScoring;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Parity of the PHP port with the TypeScript engine (fixture generated from source commit f73c917). */
final class StrengthScoringTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function rows(): array
    {
        $rows = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/strength/parity.json'), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($rows as $i => $row) {
            $cases['row '.$i] = [$row['input'], $row['expected']];
        }

        return $cases;
    }

    public function test_fixture_is_broad_enough(): void
    {
        $this->assertGreaterThanOrEqual(40, count(self::rows()));
    }

    #[DataProvider('rows')]
    public function test_matches_source_engine(array $input, array $expected): void
    {
        app()->setLocale('ar');
        $r = StrengthScoring::compute($input);

        $this->assertEqualsWithDelta($expected['total'], $r['total'], 1e-9);
        $this->assertSame($expected['status'], $r['status']);
        $this->assertCount(count($expected['axes']), $r['axes']);
        foreach ($expected['axes'] as $i => $axis) {
            $this->assertSame($axis['key'], $r['axes'][$i]['key']);
            $this->assertEqualsWithDelta($axis['score'], $r['axes'][$i]['score'], 1e-9, $axis['key']);
            $this->assertEqualsWithDelta($axis['max'], $r['axes'][$i]['max'], 1e-9, $axis['key']);
            $this->assertSame($axis['label'], __('strength.axes.'.$axis['key']));
            $this->assertSame($axis['reason'], StrengthScoring::render($r['axes'][$i]['reason']), $axis['key']);
        }
        foreach ($expected['financials'] as $k => $v) {
            if ($v === null) {
                $this->assertNull($r['financials'][$k], $k);
            } else {
                $this->assertEqualsWithDelta($v, $r['financials'][$k], 1e-9, $k);
            }
        }
        $this->assertSame($expected['rejectReasons'], array_map(StrengthScoring::render(...), $r['reject_reasons']));
        $this->assertSame($expected['recommendations'], array_map(StrengthScoring::render(...), $r['recommendations']));
    }

    /** @return array<string, mixed> */
    private function project(array $over = []): array
    {
        return $over + [
            'profession_type' => 'specialized', 'experience' => 'strong', 'market_demand' => 'actual', 'place_status' => 'owned',
            'dedication' => 'full', 'employment' => 'no_need_or_more', 'marketing' => 'proven', 'license' => 'have_or_no_need',
            'competition' => 'low', 'debt' => 'no_need', 'annual_rent' => 0, 'setup_cost' => 3000, 'monthly_operating' => 500,
            'monthly_salaries' => 300, 'monthly_revenue' => 2000, 'debt_amount' => null,
        ];
    }

    private function foodBasket(array $r): float
    {
        foreach ($r['axes'] as $axis) {
            if ($axis['key'] === 'food_basket_profit') {
                return $axis['score'];
            }
        }
        $this->fail('food basket axis missing');
    }

    public function test_food_basket_converts_non_usd_profit_to_dollars(): void
    {
        // Net profit 1200/month. In USD it is 1200 (top mark 8); at 8000 per dollar it is 0.15 (mark 1).
        $input = $this->project(['monthly_revenue' => 1700, 'monthly_operating' => 500, 'monthly_salaries' => 0]);
        $usd = StrengthScoring::compute($input);
        $syp = StrengthScoring::compute($input + ['currency' => 'SYP', 'exchange_rate' => 8000]);

        $this->assertSame(8.0, $this->foodBasket($usd));
        $this->assertSame(1.0, $this->foodBasket($syp));
        $this->assertEqualsWithDelta(1200.0, $syp['financials']['monthlyNetProfit'], 1e-9);
        $this->assertStringContainsString('SYP', StrengthScoring::render($syp['axes'][1]['reason'], 'en'));
        $this->assertStringContainsString('$', StrengthScoring::render($usd['axes'][1]['reason'], 'en'));
    }

    public function test_food_basket_bands_at_a_half_step_with_a_rate(): void
    {
        // 2 per dollar: 400 monthly profit = 200 dollars (mark 4); 500 = 250 dollars (mark 6); 100 = 50 dollars (mark 2).
        $at = fn (float $profit): float => $this->foodBasket(StrengthScoring::compute(
            $this->project(['monthly_revenue' => $profit + 500, 'monthly_salaries' => 0]) + ['currency' => 'EUR', 'exchange_rate' => 2]
        ));
        $this->assertSame(4.0, $at(400));
        $this->assertSame(6.0, $at(500));
        $this->assertSame(2.0, $at(100));
        $this->assertSame(8.0, $at(600));
    }

    /** X9.4: on a page every amount is an LTR isolate, so the minus sign stays with the number in Arabic; render() itself is unchanged. */
    public function test_display_isolates_amounts_with_sign_and_currency(): void
    {
        $message = ['key' => 'reject.loss', 'params' => ['amount' => -36000000, 'cur' => 'SYP']];
        $plain = StrengthScoring::render($message, 'ar');
        $this->assertStringContainsString('-36,000,000 SYP', $plain);
        $this->assertStringNotContainsString("\u{2066}", $plain);
        $this->assertStringContainsString("\u{2066}-36,000,000 SYP\u{2069}", StrengthScoring::display($message, 'ar'));
        $this->assertSame(str_replace(["\u{2066}", "\u{2069}"], '', StrengthScoring::display($message, 'en')), StrengthScoring::render($message, 'en'));
    }
}
