<?php

namespace Tests\Unit;

use App\Services\Kobo\KoboRules;
use Tests\TestCase;

/** X10-T1: the rule vectors file the JavaScript port is tested against matches what the PHP engine answers now. */
class KoboRuleVectorsTest extends TestCase
{
    private const FILE = __DIR__.'/../Fixtures/kobo-rule-vectors.json';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../tools/kobo/export-rule-vectors.php';
        app()->setLocale('en');
    }

    public function test_committed_vectors_equal_a_fresh_run(): void
    {
        $fresh = json_encode(kobo_rule_vectors(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $this->assertSame($fresh, (string) file_get_contents(self::FILE), 'Run: php tools/kobo/export-rule-vectors.php');
    }

    public function test_every_distinct_expression_of_form_rules_is_covered(): void
    {
        $covered = array_column(json_decode((string) file_get_contents(self::FILE), true)['expressions'], 'expr');
        $expected = [];
        foreach (KoboRules::all() as $rules) {
            foreach ($rules as $rule) {
                $expected = [...$expected, ...($rule['relevant'] ?? []), ...(isset($rule['constraint']) ? [$rule['constraint']] : [])];
            }
        }
        $expected = array_unique($expected);
        $this->assertNotEmpty($expected);
        $this->assertSame([], array_values(array_diff($expected, $covered)));
    }

    public function test_every_catalog_form_has_a_case_and_repeat_forms_have_rows(): void
    {
        $forms = json_decode((string) file_get_contents(self::FILE), true)['forms'];
        $this->assertNotEmpty($forms);
        $withRepeats = 0;
        foreach ($forms as $form) {
            $this->assertNotEmpty($form['cases']);
            if ($form['groups'] !== []) {
                $withRepeats++;
                $this->assertNotEmpty(array_filter($form['cases'], fn ($c) => $c['r'] !== []));
            }
        }
        $this->assertGreaterThan(0, $withRepeats);
    }
}
