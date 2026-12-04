<?php

/*
 * Writes tests/Fixtures/kobo-rule-vectors.json: what the PHP rule engine (App\Services\Kobo\KoboRules and the hidden / required /
 * constraint logic of KoboVisitService) answers for generated inputs, so the JavaScript port (resources/js/offline/rules.js) is tested
 * against the very same file (tests/js/rules.test.mjs). Deterministic: no timestamps, fixed order, own LCG seeded with a constant.
 *
 *   php tools/kobo/export-rule-vectors.php
 *
 * FIXTURE SHAPE (the contract for the JS test)
 *
 * {
 *   "expressions": [                      every distinct relevant / constraint expression of resources/kobo/form-rules.json
 *     { "expr": "<XLSForm-ish text, ${path} already resolved>",
 *       "kind": "relevant" | "constraint" | "synthetic",   (synthetic = grammar corner cases not in form-rules.json)
 *       "cases": [ { "ctx": { "<path>": "<answer text>" }, "result": true|false } ] } ]
 *       Evaluate: test(expr, p => ctx[p] ?? '') must equal result. A path missing from ctx reads as ''. Values are trimmed text;
 *       select_multiple answers are space separated codes (extra spaces occur).
 *
 *   "forms": { "<form uid>": {
 *       "fields": [ { "index": n, "path": "...", "group": null | "<repeat group path>", "role": null | "project"|"person"|"visitor"|"plate" } ],
 *       "groups": { "<repeat group path>": g },     (g = repeat group number used in `r` and in the results)
 *       "cases": [ { "name": "...",
 *           "a": { "<field index>": "<answer>" },            flat answers by field index (as sent by the page)
 *           "r": { "<g>": [ { "<field index>": "<answer>" } ] },   repeat rows per group number
 *           "hidden": { "flat": [index...], "rows": { "<g>": { "<row>": [index...] } }, "groups": [g...] },
 *               = KoboVisitService::hidden(spec, a, r), all lists ascending
 *           "error": null | "a.<index>" | "r.<g>.<row>.<index>" } ] } }
 *       "error" = the first validation error key of KoboVisitService::answers() (required / constraint only; cases that fail on the
 *       value type or choice checks of clean() are never generated). The page-only fields of role project / person / visitor are
 *       not asked by answers() (never required, never checked) but hidden() still reports them. The form row used for spec() is a plain
 *       opening form (no project-number / stage / visitor / vehicle fields configured), as spec() needs no database.
 * }
 *
 * hidden() and answers() are public / private methods of a service that needs a database through its constructor; this tool builds the
 * service without its constructor and calls answers() by reflection. No app code is changed.
 */

use App\Services\Kobo\KoboCatalog;
use App\Services\Kobo\KoboRules;
use App\Services\Kobo\KoboVisitService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

/** @return array{expressions: list<array>, forms: array<string, array>} */
function kobo_rule_vectors(): array
{
    return ['expressions' => kobo_vectors_expressions(), 'forms' => kobo_vectors_forms()];
}

// ------------------------------------------------------------------ expressions

function kobo_vectors_expressions(): array
{
    $seen = [];
    foreach (KoboRules::all() as $rules) {
        foreach ($rules as $rule) {
            foreach ($rule['relevant'] ?? [] as $expr) {
                $seen[$expr] ??= 'relevant';
            }
            if (isset($rule['constraint'])) {
                $seen[$rule['constraint']] = ($seen[$rule['constraint']] ?? null) === 'relevant' ? 'relevant' : 'constraint';
            }
        }
    }
    ksort($seen);
    foreach ([
        "\${a/x} = 'p' or \${a/y} = 'q' and \${a/z} = 'r'",
        "selected(\${a/m}, 'one')",
        "\${a/x} != 'p' and selected(\${a/m}, 'one') or \${a/y} = \${a/z}",
        'not(${a/x}) and count-selected(${a/m}) > 2',
    ] as $expr) {
        $seen[$expr] = 'synthetic';
    }

    $out = [];
    foreach ($seen as $expr => $kind) {
        $cases = [];
        foreach (kobo_vectors_contexts((string) $expr) as $ctx) {
            $cases[] = ['ctx' => (object) $ctx, 'result' => KoboRules::test((string) $expr, fn (string $p): string => $ctx[$p] ?? '')];
        }
        $out[] = ['expr' => (string) $expr, 'kind' => $kind, 'cases' => $cases];
    }

    return $out;
}

/** @return list<array<string, string>> contexts (empty values omitted), deterministic */
function kobo_vectors_contexts(string $expr): array
{
    preg_match_all('/\$\{([^}]+)\}/', $expr, $m);
    $paths = array_values(array_unique($m[1]));
    preg_match_all("/'([^']*)'/", $expr, $m);
    $literals = array_values(array_unique($m[1]));
    $multi = str_contains($expr, 'selected(');

    $pool = ['', ...$literals, 'zz_other'];
    if ($literals !== []) {
        $pool[] = ' '.$literals[0].'  zz_other ';
        $pool[] = 'zz_other '.$literals[count($literals) - 1];
    }
    if ($multi && count($literals) > 1) {
        $pool[] = $literals[0].' '.$literals[1];
    }
    $pool[] = 'v1';
    $pool = array_values(array_unique($pool));

    $combos = [];
    $size = count($pool) ** count($paths);
    if ($paths === []) {
        $combos[] = [];
    } elseif ($size <= 400) {
        $idx = array_fill(0, count($paths), 0);
        for ($n = 0; $n < $size; $n++) {
            $combos[] = array_map(fn ($i) => $pool[$i], $idx);
            for ($k = count($idx) - 1; $k >= 0; $k--) {
                if (++$idx[$k] < count($pool)) {
                    break;
                }
                $idx[$k] = 0;
            }
        }
    } else {
        $n = count($paths);
        $combos[] = array_fill(0, $n, '');
        $combos[] = array_fill(0, $n, 'same');
        $combos[] = array_map(fn ($i) => 'd'.$i, range(0, $n - 1));
        for ($i = 0; $i < $n; $i++) {
            $row = array_map(fn ($j) => 'd'.$j, range(0, $n - 1));
            $row[$i] = '';
            $combos[] = $row;
            for ($j = 0; $j < $n; $j++) {
                if ($j !== $i) {
                    $row = array_map(fn ($k) => 'd'.$k, range(0, $n - 1));
                    $row[$i] = $row[$j];
                    $combos[] = $row;
                }
            }
        }
        $seed = 20261204;
        for ($s = 0; $s < 40; $s++) {
            $row = [];
            for ($i = 0; $i < $n; $i++) {
                $seed = ($seed * 1103515245 + 12345) % 2147483648;
                $row[] = ['', 'd0', 'd1', 'd2', 'same'][$seed % 5];
            }
            $combos[] = $row;
        }
    }

    $out = [];
    foreach ($combos as $combo) {
        $ctx = [];
        foreach ($paths as $i => $path) {
            if ($combo[$i] !== '') {
                $ctx[$path] = $combo[$i];
            }
        }
        ksort($ctx);
        $out[json_encode($ctx, JSON_UNESCAPED_UNICODE)] = $ctx;
    }

    return array_values($out);
}

// ------------------------------------------------------------------ whole forms

function kobo_vectors_forms(): array
{
    $service = (new ReflectionClass(KoboVisitService::class))->newInstanceWithoutConstructor();
    $answers = new ReflectionMethod($service, 'answers');
    $clean = array_map(fn ($k) => (string) __('kobo.errors.'.$k), ['choice', 'number', 'date', 'long', 'repeat_max']);
    $uids = array_keys(KoboCatalog::forms());
    sort($uids);

    $out = [];
    foreach ($uids as $uid) {
        $form = (object) ['form_uid' => $uid, 'project_number_field' => null, 'visitor_choice_field' => null, 'visitor_text_field' => null,
            'vehicle_number_field' => null, 'stage_field' => null, 'fixed_stage' => null, 'visit_type' => 'opening'];
        $spec = $service->spec($form);
        if ($spec['fields'] === []) {
            continue;
        }
        $cases = [];
        foreach (kobo_vectors_inputs($uid, $spec) as $name => [$a, $r]) {
            $error = null;
            try {
                $answers->invoke($service, $spec, ['a' => $a, 'r' => $r], []);
            } catch (ValidationException $e) {
                $error = array_key_first($e->errors());
                if (in_array($e->errors()[$error][0], $clean, true)) {
                    continue;
                }
            }
            $hidden = $service->hidden($spec, $a, $r);
            $rows = [];
            foreach ($hidden['rows'] as $g => $byRow) {
                ksort($byRow);
                foreach ($byRow as $i => $idx) {
                    $idx = array_keys($idx);
                    sort($idx);
                    $rows[$g][$i] = $idx;
                }
                ksort($rows[$g]);
            }
            ksort($rows);
            $flat = array_keys($hidden['flat']);
            sort($flat);
            $groups = array_keys($hidden['groups']);
            sort($groups);
            $cases[] = ['name' => $name, 'a' => kobo_vectors_obj($a), 'r' => kobo_vectors_obj(array_map(fn ($rs) => array_map('kobo_vectors_obj', $rs), $r)),
                'hidden' => ['flat' => $flat, 'rows' => kobo_vectors_obj(array_map('kobo_vectors_obj', $rows)), 'groups' => $groups], 'error' => $error];
        }
        $out[$uid] = [
            'fields' => array_map(fn ($f) => ['index' => $f['index'], 'path' => $f['path'], 'group' => $f['group'], 'role' => $f['role']], $spec['fields']),
            'groups' => (object) $spec['groups'],
            'cases' => $cases,
        ];
    }

    return $out;
}

function kobo_vectors_obj(array $a): object
{
    ksort($a);

    return (object) $a;
}

/** @return array<string, array{0: array<int, string>, 1: array<int, list<array<int, string>>>}> name => [a, r] */
function kobo_vectors_inputs(string $uid, array $spec): array
{
    $byPath = array_column($spec['fields'], null, 'path');
    $base = function (array $field, int $k = 0): string {
        $codes = array_column($field['choices'], 'code');

        return match ($field['kind']) {
            'select_one' => $codes === [] ? 'x' : (string) $codes[($field['index'] + $k) % count($codes)],
            'select_multiple' => $codes === [] ? 'x' : (string) $codes[($field['index'] + $k) % count($codes)],
            'integer' => (string) (10 + $field['index']),
            'decimal' => '1.5',
            'date' => '2026-01-15',
            'geopoint' => '33.5 36.3 0 0',
            default => 'v'.$field['index'],
        };
    };
    // Which literals the form's show-ifs compare each path with.
    $literals = [];
    $constraints = [];
    foreach (KoboRules::all()[$uid] ?? [] as $path => $rule) {
        foreach ($rule['relevant'] ?? [] as $expr) {
            preg_match_all('/\$\{([^}]+)\}\s*=\s*\'([^\']*)\'|selected\(\s*\$\{([^}]+)\}\s*,\s*\'([^\']*)\'\s*\)/u', $expr, $mm, PREG_SET_ORDER);
            foreach ($mm as $hit) {
                $p = ($hit[1] ?? '') !== '' ? $hit[1] : ($hit[3] ?? '');
                $v = ($hit[1] ?? '') !== '' ? $hit[2] : ($hit[4] ?? '');
                in_array($v, $literals[$p] ?? [], true) || $literals[$p][] = $v;
            }
        }
        if (isset($rule['constraint'])) {
            $constraints[$path] = $rule['constraint'];
        }
    }
    ksort($literals);

    $flatFields = array_values(array_filter($spec['fields'], fn ($f) => $f['group'] === null));
    $groups = array_flip($spec['groups']);
    $fill = function (array $fields, int $k = 0) use ($base): array {
        $values = [];
        foreach ($fields as $f) {
            $values[$f['index']] = $base($f, $k);
        }

        return $values;
    };
    $overlay = function (array $values, array $fields, int $t) use ($literals): array {
        foreach ($fields as $f) {
            $options = array_values(array_filter($literals[$f['path']] ?? [], fn ($v) => $f['choices'] === [] || in_array($v, array_column($f['choices'], 'code'), true)));
            if ($options !== []) {
                $values[$f['index']] = $options[$t % count($options)];
            }
        }

        return $values;
    };

    $all = $fill($flatFields);
    $cases = ['empty' => [[], []], 'all_answered' => [$all, []]];
    for ($t = 0; $t < 3; $t++) {
        $trig = $overlay($all, $flatFields, $t);
        $trig !== $all && $cases["triggers_$t"] = [$trig, []];
    }
    if ($groups !== []) {
        $r0 = [];
        $r1 = [];
        $rt = [];
        foreach (array_keys($groups) as $g) {
            $gf = array_values(array_filter($spec['fields'], fn ($f) => $f['group'] === $groups[$g]));
            $r0[$g] = [$fill($gf), $fill($gf, 1)];
            $r1[$g] = [$fill($gf), []];
            $rt[$g] = [$overlay($fill($gf), $gf, 0), $overlay($fill($gf, 1), $gf, 1)];
        }
        $cases['repeat_two_rows'] = [$all, $r0];
        $cases['repeat_second_row_empty'] = [$all, $r1];
        $cases['repeat_triggers'] = [$overlay($all, $flatFields, 0), $rt];
        $cases['repeat_triggers_empty_page'] = [[], $rt];
    }
    // A constraint field equal to the first other path it compares with (the constraint then fails when it is a "!=").
    $n = 0;
    foreach ($constraints as $path => $expr) {
        preg_match_all('/\$\{([^}]+)\}/', $expr, $m);
        $others = array_values(array_filter(array_unique($m[1]), fn ($p) => $p !== $path && isset($byPath[$p])));
        if ($others === [] || ! isset($byPath[$path])) {
            continue;
        }
        $f = $byPath[$path];
        $o = $byPath[$others[0]];
        if ($f['group'] === null && $o['group'] === null) {
            $v = $all;
            $v[$f['index']] = $v[$o['index']];
            $cases['constraint_equal_'.$n++] = [$v, []];
        } elseif ($f['group'] !== null && $o['group'] === $f['group']) {
            $g = array_search($f['group'], $groups, true);
            $gf = array_values(array_filter($spec['fields'], fn ($x) => $x['group'] === $f['group']));
            $row = $fill($gf);
            $row[$f['index']] = $row[$o['index']];
            $cases['constraint_equal_'.$n++] = [$all, [$g => [$row]]];
        }
    }

    return $cases;
}

// ------------------------------------------------------------------ main

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    require __DIR__.'/../../vendor/autoload.php';
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $app->setLocale('en');
    $json = json_encode(kobo_rule_vectors(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $target = __DIR__.'/../../tests/Fixtures/kobo-rule-vectors.json';
    file_put_contents($target, $json."\n");
    $v = json_decode($json, true);
    echo 'expressions: '.count($v['expressions']).', forms: '.count($v['forms']).', form cases: '.array_sum(array_map(fn ($f) => count($f['cases']), $v['forms'])).', bytes: '.strlen($json)."\n";
}
