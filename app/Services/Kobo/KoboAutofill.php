<?php

declare(strict_types=1);

namespace App\Services\Kobo;

use Illuminate\Support\Facades\DB;

/**
 * The basic-information questions of the Kobo forms that the website already knows from the project file, so they are not typed again
 * (owner request, 1 Dec 2026). The answer is still written into the visit's `raw_json`, as Kobo stored it, so results and statistics read it.
 *
 * - project number, beneficiary name and the staff companion list are not asked (page header and the visitor accounts);
 * - donor (`projects.donor_id`) and profession (`projects.career_id`, else the speciality) are shown read-only when the file holds them;
 * - area (`projects.street_id`), address details, plate and car type (`project_vehicles.project_id`) are prefilled and may be corrected.
 *
 * A value the file does not hold leaves the question as it is on the form.
 */
final class KoboAutofill
{
    /** Roles the page fills by itself. */
    public const ROLES = ['project', 'person', 'visitor'];

    /** Sources shown read-only; the others are only a starting value. */
    private const LOCKED = ['donor', 'career'];

    private const SOURCES = ['donor', 'career', 'area', 'address', 'plate', 'car_type'];

    /** What answers a question of the basic-information groups: a role, a project-file source, or null. */
    private static function match(string $uid, array $field): ?string
    {
        $path = (string) $field['path'];
        if (! in_array(explode('/', $path)[0], KoboCatalog::EXCLUDED_GROUPS, true)) {
            return null;
        }
        $label = KoboCatalog::normalize((string) $field['label']);
        $choice = KoboCatalog::kind($field) === 'select_one';

        return match (true) {
            str_starts_with($label, 'رقم المشروع') => 'project',
            preg_match('/^[أا]سم الم(ست|تس)فيد/u', $label) === 1 => 'person',
            // The staff list only; "names of the companions" of another department is asked under its own show-if.
            $choice && str_contains($label, 'مرافق') && ! isset(KoboRules::for($uid, $path)['relevant']) => 'visitor',
            $label === 'المتبرع' => 'donor',
            $label === 'المهنة' => 'career',
            $choice && preg_match('/^(العنوان|عنوان|المنطقة)/u', $label) === 1 => 'area',
            preg_match('/^(تفصيل|تفاصيل) العنوان/u', $label) === 1 => 'address',
            $label === 'رقم اللوحة' => 'plate',
            $label === 'نوع السيارة' => 'car_type',
            default => null,
        };
    }

    public static function role(string $uid, array $field): ?string
    {
        $match = self::match($uid, $field);

        return in_array($match, [...self::ROLES, 'plate'], true) ? $match : null;
    }

    public static function source(string $uid, array $field): ?string
    {
        $match = self::match($uid, $field);

        return in_array($match, self::SOURCES, true) ? $match : null;
    }

    /**
     * The answers the project file gives. $stored: a saved visit's answers; a read-only answer already saved stays as it was.
     *
     * @return array<int, array{value: string, text: string, locked: bool}> by field index
     */
    public function fill(object $project, array $spec, array $stored = []): array
    {
        $known = null;
        $out = [];
        foreach ($spec['fields'] as $field) {
            if ($field['auto'] === null || $field['group'] !== null) {
                continue;
            }
            $locked = in_array($field['auto'], self::LOCKED, true);
            $kept = $locked && is_scalar($stored[$field['path']] ?? null) ? trim((string) $stored[$field['path']]) : '';
            $value = $kept !== '' ? $kept : $this->value($field, ($known ??= $this->known($project))[$field['auto']], $locked);
            if ($value === null) {
                continue;
            }
            $out[$field['index']] = ['value' => $value, 'text' => KoboCatalog::display(['type' => $field['kind'], 'choices' => $field['choices']], $value), 'locked' => $locked];
        }

        return $out;
    }

    /** @param list<string> $names the file's value, in its spellings */
    private function value(array $field, array $names, bool $locked): ?string
    {
        if ($names === []) {
            return null;
        }
        if ($field['kind'] === 'select_one' && $field['choices'] !== []) {
            $wanted = array_map($this->fold(...), $names);
            foreach ($field['choices'] as $choice) {
                if (array_intersect($wanted, [$this->fold((string) $choice['code']), $this->fold((string) $choice['label'])]) !== []) {
                    return (string) $choice['code'];
                }
            }

            // A donor newer than the form is stored by name; an area outside the list is left for the visitor to choose.
            return $locked ? $names[0] : null;
        }
        if (in_array($field['kind'], ['integer', 'decimal'], true)) {
            return preg_match('/\A\d{1,15}\z/', $names[0]) === 1 ? $names[0] : null;
        }

        return $names[0];
    }

    private function fold(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text);
    }

    /** @return array<string, list<string>> per source, the file's value (empty when the file holds none) */
    private function known(object $project): array
    {
        $clean = fn (mixed ...$values) => array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $values), fn ($v) => $v !== '')));
        $donor = ($project->donor_id ?? null) === null ? null : DB::table('donors')->where('id', $project->donor_id)->first(['name_en', 'name_ar', 'abbreviation']);
        $career = ($project->career_id ?? null) === null ? null : DB::table('careers')->where('id', $project->career_id)->value('name_ar');
        $street = ($project->street_id ?? null) === null ? null : DB::table('streets')->where('id', $project->street_id)->value('name_ar');
        $car = DB::table('project_vehicles')->where('project_id', $project->id)->whereNull('deleted_at')->orderByDesc('id')->first(['plate_number', 'make', 'model', 'model_year']);
        $plate = $car->plate_number ?? DB::table('visits')->where('project_id', $project->id)->whereNull('deleted_at')->whereNotNull('vehicle_number')->orderByDesc('id')->value('vehicle_number');

        return [
            'donor' => $clean($donor->name_en ?? '', $donor->name_ar ?? '', $donor->abbreviation ?? ''),
            'career' => $clean($career ?: ($project->speciality ?? '')),
            'area' => $clean($street),
            'address' => $clean(trim((string) ($project->address_after_fund ?? '')) ?: ($project->place_address ?? '')),
            'plate' => $clean($plate),
            'car_type' => $clean(implode(' ', $clean($car->make ?? '', $car->model ?? '', $car->model_year ?? ''))),
        ];
    }
}
