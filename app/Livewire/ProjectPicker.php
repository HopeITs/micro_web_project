<?php

namespace App\Livewire;

use App\Services\Kobo\KoboVisitService;
use App\Services\Search\GlobalSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Add new" from a general list page (owner request, 22 Nov 2026): a button that opens a search by project number or beneficiary name,
 * limited to the cities where the account holds the page's write capability; each result opens (only projects in cities where the account also holds what the target page needs, GlobalSearch::alsoFor) the target page of that project
 * (its checklist, its special cases), where the service checks the capability again. The term travels in the Livewire request, not a URL.
 */
class ProjectPicker extends Component
{
    /** Route opened for the chosen project; it takes `project` (and `locale`). */
    #[Locked]
    public string $target = '';

    /** Capability the account must hold in the project's city to see it here. */
    #[Locked]
    public string $capability = '';

    #[Locked]
    public string $label = '';

    /** Extra query added to the target link, e.g. ['new' => 1]. */
    #[Locked]
    public array $query = [];

    public string $term = '';

    public const LIMIT = 12;

    public function mount(string $target, string $capability, string $label, array $query = []): void
    {
        abort_unless(Route::has($target), 500);
        $this->target = $target;
        $this->capability = $capability;
        $this->label = $label;
        $this->query = $query;
    }

    public function render(GlobalSearch $search): View
    {
        $results = $this->term === '' ? [] : $search->projectsFor(auth()->user(), $this->term, $this->capability, self::LIMIT, GlobalSearch::alsoFor($this->target));
        $locale = app()->getLocale();
        foreach ($results as &$item) {
            $item['url'] = route($this->target, ['locale' => $locale, 'project' => $item['project']] + $this->query);
        }

        unset($item);
        // A project that cannot take a Kobo visit (unfunded, rehabilitation) is listed last with the reason, and not offered.
        if ($this->target === 'kobo.visit.create' && $results !== []) {
            $projects = DB::table('projects')->whereIn('id', array_column($results, 'project'))->get()->keyBy('id');
            foreach ($results as $i => $result) {
                $reason = app(KoboVisitService::class)->blocked($projects[$result['project']]);
                $results[$i]['blocked'] = $reason === null ? null : __('kobo.blocked.'.$reason);
            }
            usort($results, fn ($a, $b) => ($a['blocked'] !== null) <=> ($b['blocked'] !== null));
        }

        return view('livewire.project-picker', ['results' => $results]);
    }
}
