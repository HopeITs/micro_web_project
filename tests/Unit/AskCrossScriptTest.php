<?php

namespace Tests\Unit;

use App\Services\Ask\AskSkeleton;
use App\Services\Ask\LocalQueryParser;
use App\Services\Ask\ParseResult;
use Carbon\CarbonImmutable;
use Database\Seeders\CitiesSeeder;
use Database\Seeders\ReferenceListsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The ask box finds a lookup name typed in the other script, by abbreviation or by a configured alias (invented names only). */
class AskCrossScriptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CitiesSeeder::class, ReferenceListsSeeder::class]);
        app()->setLocale('ar');
    }

    private function donor(string $nameAr, ?string $abbr = null): string
    {
        return (string) DB::table('donors')->insertGetId(['name_ar' => $nameAr, 'abbreviation' => $abbr, 'sort_order' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function parse(string $question): ParseResult
    {
        $cities = DB::table('cities')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return (new LocalQueryParser)->parse('projects', $question, 'ar', $cities, CarbonImmutable::parse('2026-11-26'));
    }

    private function donorFilter(ParseResult $r): ?array
    {
        foreach ($r->filters as $f) {
            if ($f['field'] === 'donor') {
                return [$f['op'], array_map('strval', $f['values'])];
            }
        }

        return null;
    }

    public function test_the_fold_meets_across_scripts(): void
    {
        foreach ([['Caritas', 'كاريتاس'], ['Oxfam', 'أوكسفام'], ['Mission', 'ميسيون'], ['Jesuit', 'جزويت']] as [$lat, $ar]) {
            $this->assertSame(AskSkeleton::fold($lat), AskSkeleton::fold($ar), $lat);
        }
        $this->assertSame('krts', AskSkeleton::fold('Caritas'));
    }

    public function test_arabic_query_finds_a_latin_stored_donor(): void
    {
        $id = $this->donor('Karitas Demo');
        $r = $this->parse('مشاريع من كاريتاس');
        $this->assertSame(['in', [$id]], $this->donorFilter($r));
        $this->assertSame([], $r->unknown);
        $this->assertSame(['in', [$id]], $this->donorFilter($this->parse('مشاريع كاريتاس ديمو')));
        $this->assertSame(['in', [$id]], $this->donorFilter($this->parse('مشاريع لكاريتاس')));
    }

    private function fields(ParseResult $r): array
    {
        return array_column($r->filters, 'field');
    }

    public function test_funded_by_a_donor_is_the_donor_only(): void
    {
        $id = $this->donor('Karitas Demo');
        $exact = $this->donor('منظمة النور التجريبية');
        foreach (['مشاريع ممولة من كاريتاس', 'المشاريع الممولة من كاريتاس', 'مشاريع بتمويل من كاريتاس', 'مشاريع بتمويل كاريتاس', 'projects funded by Karitas Demo'] as $q) {
            $r = $this->parse($q);
            $this->assertSame(['donor'], $this->fields($r), $q);
            $this->assertSame(['in', [$id]], $this->donorFilter($r), $q);
            $this->assertSame([], $r->unknown, $q);
        }
        $this->assertSame(['in', [$exact]], $this->donorFilter($this->parse('مشاريع ممولة من منظمة النور التجريبية')));
        $this->assertSame(['donor'], $this->fields($this->parse('مشاريع ممولة من منظمة النور التجريبية')));
    }

    public function test_funded_without_a_donor_is_every_funded_project(): void
    {
        $this->donor('Karitas Demo');
        $this->assertSame(['funded'], $this->fields($this->parse('المشاريع الممولة')));
        $this->assertEqualsCanonicalizing(['funded', 'city'], $this->fields($this->parse('مشاريع ممولة في حلب')));
        $this->assertSame(['funded'], $this->fields($this->parse('funded projects')));
    }

    public function test_latin_ch_is_read_both_ways(): void
    {
        $id = $this->donor('Chamira Demo');
        $this->assertSame(['in', [$id]], $this->donorFilter($this->parse('مشاريع شاميرا')));
        $this->assertSame(['in', [$id]], $this->donorFilter($this->parse('مشاريع كاميرا')));
        $other = $this->donor('Kamira Sample');
        $this->assertEqualsCanonicalizing([$id, $other], $this->donorFilter($this->parse('مشاريع كاميرا'))[1]);
        $this->assertSame(['in', [$id]], $this->donorFilter($this->parse('مشاريع شاميرا')));
    }

    public function test_latin_query_finds_an_arabic_stored_donor(): void
    {
        $id = $this->donor('أوكسفام التجريبية');
        $r = $this->parse('oxfam projects');
        $this->assertSame(['in', [$id]], $this->donorFilter($r));
        $this->assertSame([], $r->unknown);
    }

    public function test_an_exact_name_wins_over_a_skeleton(): void
    {
        $exact = $this->donor('كاريتاس');
        $this->donor('Karitas Demo');
        $this->assertSame(['in', [$exact]], $this->donorFilter($this->parse('مشاريع كاريتاس')));
    }

    public function test_abbreviation_in_any_letter_case(): void
    {
        $id = $this->donor('Northern Relief Demo', 'NRD');
        $this->assertSame(['in', [$id]], $this->donorFilter($this->parse('NRD projects')));
        $this->assertSame(['in', [$id]], $this->donorFilter($this->parse('مشاريع nrd')));
    }

    public function test_configured_alias(): void
    {
        $id = $this->donor('Karitas Demo');
        config(['ask_aliases' => ['donor' => ['أهل الخير' => 'karitas demo']]]);
        $r = $this->parse('مشاريع أهل الخير');
        $this->assertSame(['in', [$id]], $this->donorFilter($r));
        $this->assertSame([], $r->unknown);
    }

    public function test_a_word_naming_several_donors_selects_them_all(): void
    {
        $a = $this->donor('Karitas Polonia');
        $b = $this->donor('karitas InstalLment');
        foreach (['مشاريع كاريتاس', 'مشاريع KARITAS', 'مشاريع ممولة من كاريتاس', 'projects funded by karitas', 'مشاريع ممولة من karitas'] as $q) {
            $r = $this->parse($q);
            $this->assertSame(['donor'], $this->fields($r), $q);
            $this->assertEqualsCanonicalizing([$a, $b], $this->donorFilter($r)[1], $q);
            $this->assertSame([], $r->unknown, $q);
        }
        $r = $this->parse('مشاريع كاريتاس في حلب');
        $this->assertEqualsCanonicalizing(['donor', 'city'], $this->fields($r));
        // the whole name still wins alone
        $this->assertSame(['in', [$b]], $this->donorFilter($this->parse('projects of Karitas installment')));
    }

    public function test_a_word_in_two_lists_or_too_many_values_is_not_understood(): void
    {
        $this->donor('Karitas Polonia');
        $this->donor('karitas InstalLment');
        DB::table('project_types')->insert(['name_ar' => 'Karitas Crafts', 'sort_order' => 9, 'is_active' => 1]);
        foreach (['مشاريع كاريتاس' => 'كاريتاس', 'karitas projects' => 'karitas'] as $q => $word) {
            $r = $this->parse($q);
            $this->assertSame([], $r->filters, $q);
            $this->assertSame([$word], $r->unknown, $q);
        }
        // «ممولة» then keeps meaning every funded project
        $this->assertSame(['funded'], $this->fields($this->parse('مشاريع ممولة من كاريتاس')));

        for ($n = 1; $n <= 7; $n++) {
            $this->donor("Fondation Demo {$n}");
        }
        $r = $this->parse('مشاريع فونداتيون');
        $this->assertNull($this->donorFilter($r));
        $this->assertSame(['فونداتيون'], $r->unknown);
    }

    public function test_abbreviations_skip_letters_and_vocabulary_words(): void
    {
        $cp = $this->donor('Kappa Demo', 'CP');
        $cp2 = $this->donor('Kappa Other', 'CP');
        $this->donor('Iffy Demo', 'IF');
        $this->donor('Lone Demo', 'L');
        $this->donor('Nomad Demo', 'no');
        $this->assertEqualsCanonicalizing([$cp, $cp2], $this->donorFilter($this->parse('مشاريع cp'))[1]);
        $this->assertNull($this->donorFilter($this->parse('projects l')));
        $this->assertNull($this->donorFilter($this->parse('projects no')));
        $this->assertSame(['in', [(string) DB::table('donors')->where('abbreviation', 'IF')->value('id')]], $this->donorFilter($this->parse('projects IF')));
    }

    public function test_a_short_one_word_name_matches_when_it_is_the_only_one(): void
    {
        $alma = $this->donor('Alma');
        $r = $this->parse('مشاريع ألما');
        $this->assertSame(['in', [$alma]], $this->donorFilter($r));
        $this->assertSame([], $r->unknown);
        $missio = $this->donor('Missio');
        $this->assertSame(['in', [$missio]], $this->donorFilter($this->parse('مشاريع ميسيو')));
        // «اليوم» (today) folds to the same two consonants but is a known word
        $this->assertNull($this->donorFilter($this->parse('مشاريع اليوم')));
        // a second entry, even in another list, makes it ambiguous
        DB::table('project_types')->insert(['name_ar' => 'Elmo', 'sort_order' => 9, 'is_active' => 1]);
        $r = $this->parse('مشاريع ألما');
        $this->assertSame([], $r->filters);
        $this->assertSame(['ألما'], $r->unknown);
    }

    public function test_short_words_do_not_match(): void
    {
        $this->donor('Lima Demo');
        $r = $this->parse('مشاريع ليما');
        $this->assertNull($this->donorFilter($r));
        $this->assertSame(['ليما'], $r->unknown);
    }

    public function test_a_vocabulary_word_is_never_read_by_its_skeleton(): void
    {
        $this->donor('Marfud Demo');   // skeleton of «مرفوض» (a state)
        $this->donor('Taklif Demo');   // skeleton of «تكلفة» (an amount word)
        $r = $this->parse('المشاريع المرفوضة');
        $this->assertNull($this->donorFilter($r));
        $this->assertSame('state', $r->filters[0]['field']);
        $this->assertNull($this->donorFilter($this->parse('مشاريع تكلفة')));
    }
}
