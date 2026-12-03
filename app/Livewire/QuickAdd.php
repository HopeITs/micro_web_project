<?php

namespace App\Livewire;

use App\Services\ProjectNumberAllocator;
use App\Services\Search\GlobalSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * X7 T6 "Add on a project": search a project by its number or the beneficiary's name, then see what this account may ADD on that
 * project's city (GlobalSearch::ADD_ACTIONS) and open the page that does it. With kind "finance" the search is limited to cities where
 * the account records loans, and a choice goes straight to the finance page. Nothing is saved here; every target page checks again.
 */
class QuickAdd extends Component
{
    public const LIMIT = 12;

    /** '' (all add actions) or 'finance' (only the loan and funding). */
    #[Locked]
    public string $kind = '';

    /** The chosen project; set only by choose(), which checks the city. */
    #[Locked]
    public ?int $project = null;

    public string $term = '';

    public function mount(?string $kind = null): void
    {
        $this->kind = $kind === 'finance' ? 'finance' : '';
        abort_if(app(GlobalSearch::class)->addCities(auth()->user(), $this->kind) === [], 403);
    }

    public function choose(int $project): void
    {
        $city = (int) DB::table('projects')->where('id', $project)->whereNull('deleted_at')->value('city_id');
        abort_unless($city !== 0 && in_array($city, app(GlobalSearch::class)->addCities(auth()->user(), $this->kind), true), 403);
        $this->project = $project;
    }

    public function back(): void
    {
        $this->project = null;
    }

    public function render(GlobalSearch $search): View
    {
        $account = auth()->user();
        $cities = $search->addCities($account, $this->kind);
        $locale = app()->getLocale();
        $chosen = null;
        if ($this->project !== null) {
            $row = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $this->project)->whereNull('p.deleted_at')->whereIn('p.city_id', $cities ?: [0])
                ->first(['p.id', 'p.city_id', 'p.project_number', 'p.name', 'c.code', 'c.name_ar', 'c.name_en']);
            if ($row !== null) {
                $chosen = [
                    'id' => (int) $row->id, 'number' => ProjectNumberAllocator::display((string) $row->code, (int) $row->project_number), 'name' => (string) $row->name,
                    'city' => $locale === 'en' && $row->name_en ? $row->name_en : $row->name_ar,
                    'actions' => $search->addActions($account, (int) $row->id, (int) $row->city_id, $this->kind === 'finance' ? 'loan' : null),
                ];
            }
        }
        $results = [];
        if ($chosen === null && $this->term !== '') {
            $results = $search->projectsFor($account, $this->term, $this->kind === 'finance' ? 'finance.manage' : 'projects.view', self::LIMIT, [], $cities);
            if ($this->kind === 'finance') {
                foreach ($results as &$item) {
                    $item['url'] = route('finance.show', ['locale' => $locale, 'project' => $item['project']]);
                }
                unset($item);
            }
        }

        return view('livewire.quick-add', ['chosen' => $chosen, 'results' => $results]);
    }
}
