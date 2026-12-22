<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\People\FamilyService;
use App\Services\People\PeopleService;
use App\Services\People\PersonFields;
use App\Support\ProjectListAddress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** M4.3 people pages; the list, the form, the family and the sub-tables are Livewire components that recheck every action. */
final class PeopleController
{
    /** X16: the people list is the people source of the search page; the old address opens it with its cities and filters. */
    public function index(Request $request, PeopleService $people, ProjectListAddress $address): RedirectResponse
    {
        $people->cityIds($request->user()) !== [] || abort(403);
        $people->audit($request->user(), 'people.list');
        $request->session()->reflash();

        return redirect()->route('explore.index', ['locale' => app()->getLocale(), ...$address->toPeoplePage($request->query())]);
    }

    public function create(Request $request, PeopleService $people): View
    {
        $people->cityIds($request->user(), 'people.manage') !== [] || abort(403);

        return view('people.create');
    }

    /** M4.4: the national number check (Livewire NationalCheck). */
    public function national(Request $request, PeopleService $people): View
    {
        $people->cityIds($request->user(), 'people.manage') !== [] || abort(403);

        return view('people.national');
    }

    public function show(Request $request, string $locale, int $person, PeopleService $people, FamilyService $families): View
    {
        $row = $people->person($request->user(), $person);
        $people->audit($request->user(), 'people.view', (int) $row->city_id, $person);
        $labels = [];
        foreach (PersonFields::personFlat() as $field => $spec) {
            if ($spec['kind'] === 'lookup' && $row->{$field}) {
                $value = DB::table($spec['table'])->where('id', $row->{$field})->first(['name_ar', 'name_en']);
                $labels[$field] = $value ? ($locale === 'en' && $value->name_en ? $value->name_en : $value->name_ar) : null;
            }
        }

        return view('people.show', [
            'person' => $row, 'labels' => $labels, 'city' => DB::table('cities')->where('id', $row->city_id)->first(),
            'projects' => $families->projects([$person]), 'editable' => $people->canManage($request->user(), (int) $row->city_id),
            'homes' => $families->memberships($request->user(), $person),
            // Rows per sub-table: empty ones are offered in the "add" menu instead of as empty boxes.
            'counts' => collect(PersonFields::DETAILS)->map(fn (array $table) => DB::table($table['table'])->where('person_id', $person)->whereNull('deleted_at')->count())->all(),
        ]);
    }

    public function edit(Request $request, string $locale, int $person, PeopleService $people): View
    {
        $row = $people->person($request->user(), $person);
        $people->canManage($request->user(), (int) $row->city_id) || abort(403);

        return view('people.edit', ['person' => $row]);
    }

    /** Read the identity document from one of the person's attachments (?attachment=) and approve the values beside the image. */
    public function identity(Request $request, string $locale, int $person, PeopleService $people): View
    {
        $attachment = $request->validate(['attachment' => ['nullable', 'integer', 'min:1']])['attachment'] ?? null;
        $row = $people->person($request->user(), $person);
        $people->canManage($request->user(), (int) $row->city_id) || abort(403);

        return view('people.identity', ['person' => $row, 'attachment' => $attachment]);
    }
}
