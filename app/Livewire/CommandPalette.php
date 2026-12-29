<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Ask\AskService;
use App\Services\Search\SearchBox;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * F3 "Ctrl+K" search box in the header: people, projects, questions in words, pages and what can be started, as far as the account may open them.
 * The term is component state sent in the Livewire request body, so a name or national number never
 * lands in a URL, the history or a server access log.
 *
 * X17.3.5: the one search box. What it answers, in which order, and which entry Enter opens is App\Services\Search\SearchBox. The box is on every
 * page, so it is drawn empty and asks the database nothing until it is opened (wake()). A question is recorded (redacted, engine "local") only
 * when it is chosen.
 */
class CommandPalette extends Component
{
    public string $term = '';

    /** The box was opened on this page: until then nothing is read. */
    #[Locked]
    public bool $awake = false;

    #[Locked]
    public string $locale = 'ar';

    /** X7 T3: the project whose page (or one of its pages) the palette was opened on; its actions come first. */
    #[Locked]
    public ?int $projectId = null;

    public function mount(): void
    {
        $this->locale = app()->getLocale();
        $project = request()->route()?->parameter('project');
        $this->projectId = is_numeric($project) ? (int) $project : (is_object($project) && isset($project->id) ? (int) $project->id : null);
    }

    public function wake(): void
    {
        $this->awake = true;
    }

    public function updatedTerm(): void
    {
        $this->awake = true;
        $this->term = mb_substr($this->term, 0, 100);
    }

    /** Opens the filtered list the typed question stands for (and records the question in ai_queries, redacted). */
    public function openAsk(SearchBox $box, AskService $ask): mixed
    {
        app()->setLocale($this->locale);
        $account = auth()->user();
        $url = $account instanceof WebAccount ? $box->questionUrl($account, trim($this->term)) : null;
        if ($url === null) {
            return null;
        }
        $ask->ask($account, $ask->guess($account, trim($this->term))[0], $this->term);

        return $this->redirect($url);
    }

    /** Opens the list of requests or people searched for the typed words. */
    public function openAll(string $source, SearchBox $box): mixed
    {
        app()->setLocale($this->locale);
        $account = auth()->user();
        $url = $account instanceof WebAccount ? $box->wordsUrl($account, $source, $this->term) : null;

        return $url === null ? null : $this->redirect($url);
    }

    public function render(SearchBox $box): View
    {
        app()->setLocale($this->locale);
        $account = $this->awake ? auth()->user() : null;

        return view('livewire.command-palette', $account instanceof WebAccount ? $box->answer($account, $this->term, $this->projectId)
            : ['groups' => [], 'best' => null, 'question' => null, 'examples' => [], 'lists' => []]);
    }
}
