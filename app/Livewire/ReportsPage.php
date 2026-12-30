<?php

namespace App\Livewire;

use App\Models\Report;
use App\Models\WebAccount;
use App\Services\Reports\Builder\ReportComputer;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Builder\ReportQuestion;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\Elements\Note;
use App\Services\Reports\Saved\ReportBasket;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ReportSpec;
use App\Support\ReadyReports;
use App\Support\Sections;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * X8.5b, X17.4: the reports screen (/reports/documents) and "my report" (/reports/mine: the same screen opened on the report basket).
 *
 * Without an open report: a new report, the viewer's reports and those shared with them, each downloadable directly (route
 * reports.saved.document: the same checks as a download from inside), a list or statistics started from scratch, and the ready questions
 * by subject (ReadyReports). A started
 * report is stored at once (ReportStore::create) and every change of its owner is saved when the request that made it ends
 * (ReportStore::update with lock_version: a save made meanwhile elsewhere is refused and offered again or reloaded).
 *
 * One paper: the name, the cities and years it covers, the pages one under another, each table, chart or cards item with its sentence
 * (ReportItemWords), its numbers opening their lists (ReportNumberLinks) and the person's comment (the note right after it), each item
 * computed for the viewer (ReportOutput::preview: the viewer's cities and capabilities, checked per city at compute time). A table or
 * chart changes shape in one click and "what it shows" through one sentence (measure, rows, second field, conditions) that drives
 * ReportItemEditor's draft; everything else of the draft stays in "more options" of the same block. Writing blocks store
 * {type: text, blocks: [{kind: p|h|li, text}]} where "**x**" is bold and "{{n:key}}" a live number; whatever the browser sends is
 * reduced to that shape here. The owner alone changes, shares and deletes; a shared report is read-only for others (their own cities'
 * numbers) and they may copy it; text holding a national or mobile number is refused by ReportStore.
 */
class ReportsPage extends Component
{
    /** The kinds of a writing block. */
    public const BLOCK_KINDS = ['p', 'h', 'li'];

    /** The ready questions offered beside the sentence box (reports_page.suggestions.*). */
    public const SUGGESTIONS = ['projects_state', 'projects_type', 'people_sex'];

    /** The computed figures of the screen are kept this many minutes (application cache, prefix below); files are always computed anew. */
    public const FIGURE_MINUTES = 5;

    public const FIGURE_CACHE = 'reports_page:figure:';

    /** The longest a figure of the screen may compute (the database stops the statement); files have no such limit. */
    public const FIGURE_SECONDS = 20;

    #[Locked]
    public ?int $reportId = null;

    #[Locked]
    public int $lockVersion = 0;

    /** The viewer owns the open report: it may edit, share and delete it. */
    #[Locked]
    public bool $own = true;

    /** The page is "my report" (/reports/mine): it opens the report basket, and says so when there is none. */
    #[Locked]
    public bool $mine = false;

    #[Locked]
    public bool $shared = false;

    #[Locked]
    public ?string $owner = null;

    #[Locked]
    public ?string $templateKey = null;

    /** A saved report naming only cities the viewer may not see: no figures until cities of the viewer's own are chosen. */
    #[Locked]
    public bool $outOfScope = false;

    /** The last automatic save was refused because the report was saved meanwhile elsewhere. */
    #[Locked]
    public bool $conflict = false;

    /** Changes when the server rewrites a writing block, so the browser editor takes the new text. */
    #[Locked]
    public int $rev = 0;

    /** The report a start button stored in this window, while nothing in it has been changed: going back deletes it again. */
    #[Locked]
    public ?int $fresh = null;

    /** @var array<string, string> figures (by their cache hash) that took too long or were refused here, with the reason shown */
    #[Locked]
    public array $failedFigures = [];

    public string $name = '';

    /** @var list<array<string, mixed>> the definition being edited */
    public array $pages = [];

    /** @var list<int|string> */
    public array $cities = [];

    public string $yearFrom = '';

    public string $yearTo = '';

    /** The page the open table, chart or numbers editor belongs to. */
    public int $current = 0;

    /** "Start from scratch": the source, a list or numbers, and what the numbers are divided by. */
    public string $scratchSource = 'projects';

    public string $scratchShow = 'numbers';

    public string $scratchBy = '';

    public string $question = '';

    public string $questionKind = 'table';

    /** Where a question's table or chart goes: a page and the place in it (null: a new page at the end). */
    #[Locked]
    public ?int $askPage = null;

    #[Locked]
    public ?int $askIndex = null;

    public string $saveAsName = '';

    public bool $dirty = false;

    /** The table, chart or numbers being changed (its index on the page $current), and its form (ReportItemEditor::draft()). */
    #[Locked]
    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $draft = [];

    /** The item as it was when its editor opened: "undo" puts it back. */
    #[Locked]
    public ?array $editingOriginal = null;

    /** @var list<string> live numbers added with "+ number": their {{n:key}} is written at the end of the text */
    #[Locked]
    public array $insertKeys = [];

    public bool $showConditions = false;

    public ?string $draftError = null;

    public ?string $message = null;

    public ?string $error = null;

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }

    private function store(): ReportStore
    {
        return app(ReportStore::class);
    }

    private function editor(): ReportItemEditor
    {
        return app(ReportItemEditor::class);
    }

    public function mount(bool $mine = false): void
    {
        abort_unless(app(ReportStore::class)->allowed($this->account()), 403);
        $this->mine = $mine;
        if ($mine) {
            $this->openBasket();

            return;
        }
        $id = request()->query('r');
        if (is_string($id) && preg_match('/\A\d{1,9}\z/', $id) === 1) {
            $this->openReport((int) $id);
        }
        $this->takeIncoming(request()->query('add'));
    }

    private function openBasket(): void
    {
        $basket = app(ReportBasket::class)->current($this->account());
        if ($basket !== null) {
            $this->openReport((int) $basket->id);
        }
    }

    /** "My report" again from nothing: a new basket; the one shown stays among the person's reports. */
    public function startNew(): void
    {
        if ($this->templateKey !== ReportBasket::KEY || ! $this->editable() || ! $this->flush()) {
            return;
        }
        try {
            $basket = app(ReportBasket::class)->start($this->account());
        } catch (ValidationException $e) {
            $this->refused($e);

            return;
        }
        $this->openReport((int) $basket->id);
    }

    /**
     * "Start from scratch": a list opens the data page; numbers open the statistics with the chosen division, or, inside a report of the
     * viewer's own, become its next result. Only sources the account reads and fields a report may divide by.
     */
    public function startScratch(): void
    {
        $dataset = $this->scratchSources()[$this->scratchSource] ?? null;
        if ($dataset === null || ! $this->flush()) {
            return;
        }
        $locale = app()->getLocale();
        $fields = $this->scratchFields($dataset);
        $by = isset($fields[$this->scratchBy]) ? $this->scratchBy : (string) array_key_first($fields);
        $grain = ($fields[$by]['date'] ?? false) ? 'year' : null;
        if ($this->scratchShow === 'numbers' && $by !== '' && $this->editable()) {
            $label = Lang::has('pivot.count.'.$dataset->key()) ? __('pivot.count.'.$dataset->key()) : __('reports_page.count_of', ['source' => $dataset->label()]);
            $n = $this->appendPage(['type' => 'table', 'title' => __('reports_page.question_title', ['measure' => $label, 'rows' => $fields[$by]['label']]),
                'data' => ['source' => $dataset->key(), 'rows' => array_filter(['field' => $by, 'grain' => $grain]), 'measures' => [['type' => 'count']]]]);
            if ($n !== null) {
                $this->rev++;
                $this->message = __('reports_page.answer_added');
                $this->dispatch('report-scroll', id: 'rp-page-'.($n - 1));
            }

            return;
        }
        if ($this->editable()) {
            session([ExplorePage::TARGET_KEY => ['id' => (int) $this->reportId]]);
        }
        $this->redirect($this->scratchShow === 'list' || $by === ''
            ? route('explore.index', array_filter(['locale' => $locale, 'ds' => $dataset->key(), 's' => Sections::sectionForSource($dataset->key())]))
            : route('analyze', array_filter(['locale' => $locale, 'ds' => $dataset->key(), 'rows' => $by, 'rg' => $grain])));
    }

    /** @return array<string, Dataset> the sources the account reads that the source lists offer */
    private function scratchSources(): array
    {
        return array_filter(DatasetRegistry::readableBy($this->account()), fn (string $key) => DatasetRegistry::listed($key), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, array{label: string, date: bool}> what the numbers of a source may be divided by without choosing ranges */
    private function scratchFields(Dataset $dataset): array
    {
        return array_filter($this->editor()->dimensionFields($dataset), fn (array $f) => ! $f['bands']);
    }

    public function updatedScratchSource(): void
    {
        $this->scratchBy = '';
    }

    /**
     * "Add to a report" on the summary page (ExplorePage::addToDocument): its table or chart, kept in this session under a random
     * token, becomes a new page at the end of the open report of the viewer's own, else of a new report. The token is used once.
     */
    private function takeIncoming(mixed $token): void
    {
        if (! is_string($token) || preg_match('/\A[A-Za-z0-9]{16}\z/', $token) !== 1) {
            return;
        }
        $kept = session(ExplorePage::DOCUMENT_KEY, []);
        $incoming = is_array($kept) ? ($kept[$token] ?? null) : null;
        if (! is_array($incoming) || ! is_array($incoming['item'] ?? null)) {
            return;
        }
        unset($kept[$token]);
        session([ExplorePage::DOCUMENT_KEY => $kept]);
        session()->forget(ExplorePage::TARGET_KEY);
        // X8.5c: a result sent to one report goes to that report only, and only while it is the viewer's own (checked again here).
        $wanted = isset($incoming['report']) ? (int) $incoming['report'] : null;
        if ($wanted !== null && ($this->reportId !== $wanted || ! $this->own)) {
            $this->error = __('reports_page.incoming_refused');

            return;
        }
        $fresh = false;
        if ($this->reportId === null || ! $this->own) {
            $this->startTemplate('blank');
            if ($this->reportId === null) {
                return;
            }
            $fresh = true;
        }
        if ($fresh && is_array($incoming['cities'] ?? null)) {
            // The data page's city filter becomes the new report's cities (only those the viewer may name).
            $allowed = $this->store()->cities($this->account());
            $this->cities = array_values(array_intersect(array_map('intval', $incoming['cities']), $allowed));
        }
        $notes = array_values(array_filter((array) ($incoming['notes'] ?? []), 'is_string'));
        $n = $this->appendPage($incoming['item']);
        if ($n === null) {
            return;
        }
        $page = $n - 1;
        if (is_string($incoming['page_title'] ?? null) && trim($incoming['page_title']) !== '') {
            $this->pages[$page]['title'] = mb_substr($incoming['page_title'], 0, ReportDefinition::MAX_TITLE);
        }
        $from = $incoming['from'] ?? '';
        if (is_string($from) && trim($from) !== '' && count($this->pages[$page]['items']) < ReportDefinition::MAX_ITEMS) {
            // "Came from the data page": a note item, which the definition already accepts, so it is saved with the page.
            $this->pages[$page]['items'][] = ['type' => 'note', 'text' => mb_substr($from, 0, ReportDefinition::MAX_TEXT)];
        }
        $this->changed();
        $this->message = trim(__('reports_page.incoming_added', ['n' => $n]).' '.implode(' ', $notes));
        $this->dispatch('report-scroll', id: 'rp-page-'.$page);
    }

    /**
     * "A result from the data page" in the "add here" row: the open report (kept first) is remembered in the session, so the data
     * page's menu offers "Add to: <name>" first. The result is added as a page at the end; a place inside a page is not remembered.
     */
    public function chooseFromData(): void
    {
        if (! $this->flush()) {
            return;
        }
        $this->finishEdit();
        if ($this->editable()) {
            session([ExplorePage::TARGET_KEY => ['id' => (int) $this->reportId]]);
        }
        $this->redirect(route('analyze', ['locale' => app()->getLocale()]));
    }

    /** The open report may be changed here: the viewer's own. */
    public function editable(): bool
    {
        return $this->reportId !== null && $this->own;
    }

    /**
     * A call from a page drawn before the pages or blocks were reordered (its page/block numbers may now point at another block):
     * not done, and the page is drawn again so the person sees where things are now.
     */
    private function stale(?int $rev): bool
    {
        if ($rev === null || $rev === $this->rev) {
            return false;
        }
        $this->mustRender = true;
        \Livewire\store($this)->set('skipRender', false);

        return true;
    }

    /** Something other than typed text changed in this request: the page is drawn again even when a text save came with it. */
    private bool $mustRender = false;

    private function changed(): void
    {
        $this->mustRender = true;
        \Livewire\store($this)->set('skipRender', false);
        $this->fresh = null;
        $this->dirty = true;
        $this->message = null;
        if (! $this->conflict) {
            $this->error = null;
        }
    }

    private function locationFor(?int $id): void
    {
        $basket = $this->mine && $id !== null && $this->templateKey === ReportBasket::KEY && $this->own;
        $url = $basket ? route('reports.basket', ['locale' => app()->getLocale()])
            : route('reports.documents', ['locale' => app()->getLocale(), ...($id === null ? [] : ['r' => $id])]);
        $this->js('history.replaceState(null, "", '.json_encode($url).')');
    }

    // ---------------------------------------------------------------- start, open, close

    /** A free name of the viewer's own reports: the given one, else with " (2)", " (3)" ... */
    private function freeName(string $base): string
    {
        $base = trim(mb_substr(trim($base), 0, ReportStore::MAX_NAME - 6));
        $taken = Report::query()->where('account_id', $this->account()->id)->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $name = $base;
        for ($n = 2; in_array(mb_strtolower($name), $taken, true); $n++) {
            $name = $base.' ('.$n.')';
        }

        return $name;
    }

    /** A new report from a template ("blank" starts with one empty page), stored at once and opened. */
    public function startTemplate(string $key): void
    {
        if (! in_array($key, ReportTemplates::KEYS, true) || ! $this->flush()) {
            return;
        }
        $locale = app()->getLocale();
        $template = ReportTemplates::make($key, $locale);
        $pages = $template['pages'];
        $name = $template['name'];
        if ($key === 'blank') {
            foreach ($pages as $i => $page) {
                if (($page['type'] ?? null) === 'page') {
                    $pages[$i]['items'] = [];
                }
            }
            $name = __('reports_page.new_report_name', ['date' => now()->locale($locale)->translatedFormat('j F Y')]);
        }
        try {
            $report = $this->store()->create($this->account(), $this->freeName($name), $template['template_key'], [], $pages);
        } catch (ValidationException $e) {
            $this->refused($e);

            return;
        }
        $this->openReport((int) $report->id);
        $this->fresh = $this->reportId === (int) $report->id ? $this->reportId : null;
    }

    public function openReport(int|string $id): void
    {
        if (! is_int($id) && preg_match('/\A\d{1,9}\z/', $id) !== 1) {
            return;
        }
        if (! $this->flush()) {
            return;
        }
        $opened = $this->store()->open($this->account(), (int) $id);
        if ((int) $id !== $this->reportId) {
            $this->dropFresh();
        }
        $this->fresh = null;
        $report = $opened->report;
        $this->reportId = (int) $report->id;
        $this->lockVersion = (int) $report->lock_version;
        $this->own = $opened->own;
        $this->shared = (bool) $report->is_shared;
        $this->owner = $opened->own ? null : (string) $report->account?->username;
        $this->templateKey = $report->template_key;
        $this->finishEdit();
        $this->closeAsk();
        $this->outOfScope = $opened->outOfScope;
        $this->name = (string) $report->name;
        $this->pages = array_values((array) $report->pages);
        $this->cities = array_map('intval', $opened->params['cities'] ?? []);
        $this->yearFrom = (string) ($opened->params['year_from'] ?? '');
        $this->yearTo = (string) ($opened->params['year_to'] ?? '');
        $this->current = 0;
        $this->dirty = false;
        $this->conflict = false;
        $this->error = null;
        $this->rev++;
        $this->failedFigures = [];
        $this->message = match (true) {
            $opened->outOfScope => __('reports_page.out_of_scope'),
            $opened->citiesDropped > 0 => __('reports_page.cities_dropped', ['count' => $opened->citiesDropped]),
            default => null,
        };
        $this->locationFor($this->reportId);
    }

    /** Back to the list (a pending change is saved first). */
    public function closeReport(): void
    {
        if (! $this->flush()) {
            return; // the refused save's error stays shown and the changes stay here
        }
        $this->dropFresh();
        $this->fresh = null;
        $this->finishEdit();
        $this->closeAsk();
        $this->mine = false;
        $this->reportId = null;
        $this->lockVersion = 0;
        $this->own = true;
        $this->shared = false;
        $this->owner = null;
        $this->templateKey = null;
        $this->outOfScope = false;
        $this->conflict = false;
        $this->name = '';
        $this->pages = [];
        $this->cities = [];
        $this->yearFrom = $this->yearTo = '';
        $this->dirty = false;
        $this->error = null;
        $this->locationFor(null);
    }

    /** A report a start button stored here and nobody changed is deleted again when another is opened or the list shown. */
    private function dropFresh(): void
    {
        if ($this->fresh === null || $this->fresh !== $this->reportId || $this->dirty || $this->shared || ! $this->own) {
            return;
        }
        try {
            $this->store()->delete($this->account(), $this->fresh);
        } catch (\Throwable) {
            // already gone or no longer the viewer's: nothing to clean up
        }
        $this->fresh = null;
    }

    // ---------------------------------------------------------------- pages

    /** Kept for the page list: the page whose editors open. */
    public function selectPage(int $index): void
    {
        $this->finishEdit();
        if (isset($this->pages[$index])) {
            $this->current = $index;
        }
    }

    /** A new page at the end; a cover goes first and contents after the covers. */
    public function addPage(?string $type = 'page'): void
    {
        $this->finishEdit();
        if (! $this->editable() || count($this->pages) >= ReportDefinition::MAX_PAGES) {
            return;
        }
        $covers = 0;
        while (($this->pages[$covers]['type'] ?? null) === 'cover') {
            $covers++;
        }
        [$page, $at] = match ($type) {
            'cover' => [['type' => 'cover', 'title' => $this->name !== '' ? mb_substr($this->name, 0, ReportDefinition::MAX_TITLE) : __('reports_page.new_cover')], 0],
            'contents' => [['type' => 'contents', 'title' => __('reports_page.contents')], $covers],
            default => [['type' => 'page', 'title' => __('reports_page.new_page', ['n' => count($this->pages) + 1]), 'items' => []], count($this->pages)],
        };
        array_splice($this->pages, $at, 0, [$page]);
        $this->current = $at;
        $this->rev++;
        $this->changed();
        $this->dispatch('report-scroll', id: 'rp-page-'.$at);
    }

    public function removePage(int $index, ?int $rev = null): void
    {
        if ($this->stale($rev)) {
            return;
        }
        $this->finishEdit();
        $this->closeAsk();
        if (! $this->editable() || ! isset($this->pages[$index]) || count($this->pages) <= 1) {
            return;
        }
        array_splice($this->pages, $index, 1);
        $this->current = max(0, min($this->current, count($this->pages) - 1));
        $this->rev++;
        $this->changed();
    }

    public function movePage(int $index, int $delta, ?int $rev = null): void
    {
        if ($this->stale($rev)) {
            return;
        }
        $this->finishEdit();
        $this->closeAsk();
        $to = $index + ($delta < 0 ? -1 : 1);
        if (! $this->editable() || ! isset($this->pages[$index], $this->pages[$to])) {
            return;
        }
        [$this->pages[$index], $this->pages[$to]] = [$this->pages[$to], $this->pages[$index]];
        $this->current = $to;
        $this->rev++;
        $this->changed();
        $this->dispatch('report-scroll', id: 'rp-page-'.$to);
    }

    /** The pages in a new order (their numbers, as dragged in the list of the pages). */
    public function reorder(array $order, ?int $rev = null): void
    {
        $order = array_map(fn ($n) => is_numeric($n) ? (int) $n : -1, array_values($order));
        $sorted = $order;
        sort($sorted);
        if ($this->stale($rev) || ! $this->editable() || $sorted !== array_keys($this->pages)) {
            return;
        }
        $this->finishEdit();
        $this->closeAsk();
        $this->pages = array_map(fn (int $n) => $this->pages[$n], $order);
        $this->current = 0;
        $this->rev++;
        $this->changed();
    }

    /** A new page at the end holding one table or chart; its number (1-based), or null when the report is full. */
    private function appendPage(array $item): ?int
    {
        $last = count($this->pages) - 1;
        if ($last >= 0 && ($this->pages[$last]['type'] ?? null) === 'page' && ($this->pages[$last]['items'] ?? []) === []) {
            // The empty page a blank report starts with takes it.
            $this->pages[$last]['items'][] = $item;
            if (isset($item['title'])) {
                $this->pages[$last]['title'] = (string) $item['title'];
            }
        } elseif (count($this->pages) >= ReportDefinition::MAX_PAGES) {
            $this->error = __('report_saved.errors.pages', ['max' => ReportDefinition::MAX_PAGES]);

            return null;
        } else {
            $this->pages[] = ['type' => 'page', 'title' => (string) ($item['title'] ?? __('reports_page.new_page', ['n' => count($this->pages) + 1])), 'items' => [$item]];
        }
        $this->current = count($this->pages) - 1;
        $this->changed();

        return count($this->pages);
    }

    // ---------------------------------------------------------------- items

    /** The content page an item action works on: the given page, else the current one (the page of the open editor). */
    private function contentPage(?int $page = null): ?int
    {
        $page ??= $this->current;

        return ($this->pages[$page]['type'] ?? null) === 'page' ? $page : null;
    }

    /** A writing block (text), a section title or a note at a place of a page (default: its end). */
    public function addItem(string $type, ?int $page = null, ?int $at = null): void
    {
        $this->finishEdit();
        $p = $this->contentPage($page);
        if (! $this->editable() || $p === null || count($this->pages[$p]['items']) >= ReportDefinition::MAX_ITEMS) {
            return;
        }
        $item = match ($type) {
            'section' => ['type' => 'section', 'title' => __('reports_page.new_section')],
            'text' => ['type' => 'text', 'blocks' => []],
            'note' => ['type' => 'note', 'text' => __('reports_page.new_note')],
            default => null,
        };
        if ($item === null) {
            return;
        }
        $count = count($this->pages[$p]['items']);
        $at = $at === null ? $count : max(0, min($at, $count));
        array_splice($this->pages[$p]['items'], $at, 0, [$item]);
        $this->closeAsk();
        $this->rev++;
        $this->changed();
        if ($type === 'text') {
            $this->dispatch('report-focus', id: 'rp-w-'.$p.'-'.$at);
        }
    }

    public function removeItem(int $index, ?int $page = null, ?int $rev = null): void
    {
        if ($this->stale($rev)) {
            return;
        }
        $this->finishEdit();
        $p = $this->contentPage($page);
        if (! $this->editable() || $p === null || ! isset($this->pages[$p]['items'][$index])) {
            return;
        }
        array_splice($this->pages[$p]['items'], $index, self::blockSize($this->pages[$p]['items'], $index)); // a result goes with its comment
        $this->closeAsk();
        $this->rev++;
        $this->changed();
    }

    public function moveItem(int $index, int $delta, ?int $page = null, ?int $rev = null): void
    {
        if ($this->stale($rev)) {
            return;
        }
        $this->finishEdit();
        $p = $this->contentPage($page);
        $items = $p === null ? [] : $this->pages[$p]['items'];
        if (! $this->editable() || ! isset($items[$index])) {
            return;
        }
        // A result moves with its comment, over a whole result with its comment.
        $size = self::blockSize($items, $index);
        $over = $delta < 0 ? ($index >= 2 && self::blockSize($items, $index - 2) === 2 ? 2 : 1) : self::blockSize($items, $index + $size);
        $to = $delta < 0 ? $index - $over : $index + $over;
        if ($to < 0 || $to + $size > count($items)) {
            return;
        }
        $moved = array_splice($items, $index, $size);
        array_splice($items, $to, 0, $moved);
        $this->pages[$p]['items'] = $items;
        $this->closeAsk();
        $this->rev++;
        $this->changed();
    }

    /** 2 for a table, chart or cards with its comment (the plain note right after it), else 1. */
    public static function blockSize(array $items, int $index): int
    {
        $next = $items[$index + 1] ?? null;

        return in_array($items[$index]['type'] ?? null, ['table', 'chart', 'cards'], true) && ($next['type'] ?? null) === 'note' && ! isset($next['numbers']) ? 2 : 1;
    }

    /** The person's comment on a result: the note right after it; empty takes it away. A phone or national number is refused on saving. */
    public function setComment(int $page, int $index, string $text, ?int $rev = null): void
    {
        $p = $this->contentPage($page);
        $items = $p === null ? [] : $this->pages[$p]['items'];
        if ($this->stale($rev) || ! $this->editable() || ! in_array($items[$index]['type'] ?? null, ['table', 'chart', 'cards'], true)) {
            return;
        }
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', str_replace(['{{', '}}'], '', $text)));
        $has = self::blockSize($items, $index) === 2;
        if ($text === '' ? ! $has : ($has && $items[$index + 1]['text'] === $text)) {
            return;
        }
        if (! $has && count($items) >= ReportDefinition::MAX_ITEMS) {
            $this->error = __('reports_page.page_full', ['max' => ReportDefinition::MAX_ITEMS]);

            return;
        }
        $this->finishEdit();
        if ($has === ($text === '') && isset($items[$index + ($has ? 2 : 1)])) {
            $this->rev++; // the parts after it are numbered anew
        }
        array_splice($items, $index + 1, $has ? 1 : 0, $text === '' ? [] : [['type' => 'note', 'text' => mb_substr($text, 0, ReportDefinition::MAX_TEXT)]]);
        $this->pages[$p]['items'] = $items;
        $this->closeAsk();
        $this->changed();
    }

    /** The blocks of a text item: its own, or an older item's paragraphs then bullets. */
    public static function blocksOf(array $item): array
    {
        if (isset($item['blocks']) && is_array($item['blocks'])) {
            return array_values($item['blocks']);
        }

        return [
            ...array_map(fn ($line) => ['kind' => 'p', 'text' => (string) $line], (array) ($item['paragraphs'] ?? [])),
            ...array_map(fn ($line) => ['kind' => 'li', 'text' => (string) $line], (array) ($item['bullets'] ?? [])),
        ];
    }

    /**
     * Whatever the browser sends reduced to plain blocks: a kind of p, h or li and one line of plain text without control
     * characters, "**" in pairs, "{{n:key}}" only for the item's own live numbers; empty blocks go.
     *
     * @return list<array{kind: string, text: string}>
     */
    public static function cleanBlocks(mixed $blocks, array $numberKeys): array
    {
        $clean = [];
        foreach (is_array($blocks) ? array_values($blocks) : [] as $block) {
            if (! is_array($block) || ! is_string($block['text'] ?? null)) {
                continue;
            }
            $kind = in_array($block['kind'] ?? null, self::BLOCK_KINDS, true) ? $block['kind'] : 'p';
            // Plain text: "<" stays a character (every output escapes it).
            $text = mb_substr($block['text'], 0, ReportDefinition::MAX_TEXT * 2);
            $text = (string) preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200D}\x{2028}\x{2029}\x{FEFF}]+/u', ' ', $text);
            $text = (string) preg_replace_callback('/\{\{(.*?)\}\}/su', fn ($m) => str_starts_with($m[1], 'n:') && in_array(substr($m[1], 2), $numberKeys, true) ? $m[0] : '', $text);
            $parts = preg_split('/(\{\{n:[a-z][a-z0-9_]{0,31}\}\})/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            $text = implode('', array_map(fn ($part, $i) => $i % 2 === 1 ? $part : str_replace(['{{', '}}'], '', $part), $parts, array_keys($parts)));
            $text = (string) preg_replace('/\*{3,}/', '**', $text);
            if (substr_count($text, '**') % 2 === 1) {
                $last = strrpos($text, '**');
                $text = substr($text, 0, $last).substr($text, $last + 2);
            }
            $text = str_replace('****', '', $text);
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
            if ($text === '' || trim(str_replace('**', '', $text)) === '') {
                continue;
            }
            if (mb_strlen($text) > ReportDefinition::MAX_TEXT) {
                $text = mb_substr($text, 0, ReportDefinition::MAX_TEXT);
                if (substr_count($text, '**') % 2 === 1) {
                    $last = strrpos($text, '**');
                    $text = substr($text, 0, $last).substr($text, $last + 2);
                }
                $text = rtrim($text);
            }
            $clean[] = ['kind' => $kind, 'text' => $text];
            if (count($clean) >= ReportDefinition::MAX_LINES) {
                break;
            }
        }

        return $clean;
    }

    /** The text of a writing block from the browser editor; an older text item takes the new shape. */
    public function setBlocks(int $page, int $index, mixed $blocks, ?int $rev = null): void
    {
        if ($rev !== null && $rev !== $this->rev) {
            // The pages were reordered or changed after this editor was drawn: its page/item numbers may point at another
            // block now, so the text is not taken and the page is drawn again with what is stored.
            $this->mustRender = true;
            \Livewire\store($this)->set('skipRender', false);

            return;
        }
        $p = $this->contentPage($page);
        $item = $p === null ? null : ($this->pages[$p]['items'][$index] ?? null);
        if (! $this->editable() || ($item['type'] ?? null) !== 'text') {
            return;
        }
        $clean = self::cleanBlocks($blocks, array_column((array) ($item['numbers'] ?? []), 'key'));
        $new = ['type' => 'text', 'blocks' => $clean, ...(isset($item['numbers']) ? ['numbers' => $item['numbers']] : [])];
        if ($new === $item) {
            $this->mustRender || $this->skipRender();

            return;
        }
        $quiet = $this->message === null && $this->error === null && ! $this->conflict;
        $sent = array_map(fn ($b) => is_array($b) ? ['kind' => $b['kind'] ?? null, 'text' => $b['text'] ?? null] : null, is_array($blocks) ? array_values($blocks) : []);
        $this->pages[$p]['items'][$index] = $new;
        $structural = $this->mustRender;
        $this->changed();
        $this->mustRender = $structural;
        if ($sent !== $clean) {
            $this->rev++; // the server changed the text: the editor shows the stored one
            $this->mustRender = true;

            return;
        }
        // Only the text changed: saved now, and the page (whose figures do not depend on it) is not computed again.
        $this->save();
        if ($quiet && ! $this->mustRender && $this->error === null && ! $this->dirty) {
            $this->skipRender();
        }
    }

    /** "{{n:key}}" of a live number is still in the text or note: the number cannot be removed. */
    private static function numberUsed(array $item, string $key): bool
    {
        $lines = ($item['type'] ?? null) === 'note' ? [(string) ($item['text'] ?? '')] : array_column(self::blocksOf($item), 'text');

        return str_contains(implode("\n", $lines), '{{n:'.$key.'}}');
    }

    /** A text item whose text ends with "{{n:key}}" for each of the keys it does not show yet. */
    private static function withTokens(array $item, array $keys): array
    {
        $missing = array_values(array_filter($keys, fn ($key) => ! self::numberUsed($item, $key)));
        if ($missing === [] || ($item['type'] ?? null) !== 'text') {
            return $item;
        }
        $blocks = self::blocksOf($item);
        $tokens = implode(' ', array_map(fn ($key) => '{{n:'.$key.'}}', $missing));
        if ($blocks === []) {
            $blocks[] = ['kind' => 'p', 'text' => $tokens];
        } else {
            $blocks[count($blocks) - 1]['text'] .= ' '.$tokens;
        }
        unset($item['paragraphs'], $item['bullets']);

        return ['type' => 'text', 'blocks' => $blocks, ...array_diff_key($item, ['type' => 1, 'blocks' => 1])];
    }

    /** The shape of a result (table, bars, horizontal bars, pie, or numbers: one card per row), checked like any edit of it. */
    public function setKind(int $page, int $index, string $kind, ?int $rev = null): void
    {
        if (! in_array($kind, ReportBasket::KINDS, true) || $this->stale($rev)) {
            return;
        }
        $p = $this->contentPage($page);
        $item = $p === null ? null : ($this->pages[$p]['items'][$index] ?? null);
        if (! $this->editable() || ! in_array($item['type'] ?? null, ['table', 'chart', 'cards'], true) || ! isset($item['data'])) {
            return;
        }
        if ($kind === 'number') {
            if (($item['data']['subrows'] ?? []) !== []) {
                $this->error = __('basket.number_one_row');

                return;
            }
            $this->finishEdit();
            if ($item['type'] !== 'cards') {
                $this->pages[$p]['items'][$index] = ['type' => 'cards', 'data' => $item['data']];
                $this->changed();
            }

            return;
        }
        if ($this->editing === $index && $p === $this->current && ! $this->numbersMode()) {
            $this->draft['kind'] = $kind;
            $this->tryApply();

            return;
        }
        $draft = $this->editor()->draft($item['type'] === 'cards' ? ['type' => 'table', 'data' => $item['data']] : $item);
        $draft['kind'] = $kind;
        try {
            $new = $this->editor()->item($this->account(), $draft);
        } catch (ValidationException $e) {
            $this->error = collect($e->errors())->flatten()->first();

            return;
        }
        if ($new !== $item) {
            $this->pages[$p]['items'][$index] = $new;
            $this->changed();
        }
    }

    // ---------------------------------------------------------------- editing a table, chart or numbers in place

    public function editItem(int $index, ?int $page = null): void
    {
        $this->finishEdit();
        $p = $this->contentPage($page);
        $item = $p === null ? null : ($this->pages[$p]['items'][$index] ?? null);
        if (! $this->editable() || ! in_array($item['type'] ?? null, ['table', 'chart'], true)) {
            return;
        }
        $this->current = $p;
        $this->editing = $index;
        $this->editingOriginal = $item;
        $this->draft = $this->editor()->draft($item);
        $this->showConditions = ($this->draft['where']['groups'] ?? []) !== [];
        $this->draftError = null;
    }

    /** The cards of a cards item, or the live numbers ({{n:key}}) of a text or note. */
    public function editNumbers(int $index, ?int $page = null): void
    {
        $this->finishEdit();
        $p = $this->contentPage($page);
        $item = $p === null ? null : ($this->pages[$p]['items'][$index] ?? null);
        if (! $this->editable() || ! (in_array($item['type'] ?? null, ['text', 'note'], true) || (($item['type'] ?? null) === 'cards' && isset($item['cards'])))) {
            return;
        }
        $this->current = $p;
        $this->editing = $index;
        $this->editingOriginal = $item;
        $this->draft = $this->editor()->numbersDraft($item);
        $this->draftError = null;
    }

    /** "+ number" of a writing block: a new live number, written at the end of its text and then chosen in the form under it. */
    public function addNumber(int $page, int $index, ?int $rev = null): void
    {
        if ($this->stale($rev)) {
            return;
        }
        $this->editNumbers($index, $page);
        if ($this->editing !== $index || ! $this->numbersMode() || ($this->draft['item'] ?? '') !== 'text'
            || count($this->draft['entries'] ?? []) >= ReportDefinition::MAX_NUMBERS) {
            return;
        }
        $entry = $this->editor()->newEntry($this->account(), $this->draft);
        $this->draft['entries'][] = $entry;
        $this->insertKeys = [(string) $entry['key']];
        $this->tryApply();
    }

    /** Leaves the editor; what it changed stays (every change is applied as it is made). */
    public function finishEdit(): void
    {
        $this->editing = null;
        $this->editingOriginal = null;
        $this->insertKeys = [];
        $this->draft = [];
        $this->draftError = null;
        $this->showConditions = false;
    }

    /** Puts the item back as it was when its editor opened, and leaves the editor. */
    public function cancelEdit(): void
    {
        $p = $this->contentPage();
        if ($this->editable() && $p !== null && $this->editing !== null && $this->editingOriginal !== null
            && isset($this->pages[$p]['items'][$this->editing]) && $this->pages[$p]['items'][$this->editing] !== $this->editingOriginal) {
            $this->pages[$p]['items'][$this->editing] = $this->editingOriginal;
            $this->rev++;
            $this->changed();
        }
        $this->finishEdit();
    }

    private function numbersMode(): bool
    {
        return ($this->draft['mode'] ?? null) === 'numbers';
    }

    /**
     * The form applied to its item when ReportItemEditor and ReportDefinition accept it; else the reason is shown and the item stays.
     */
    private function tryApply(): bool
    {
        $p = $this->contentPage();
        if (! $this->editable() || $p === null || $this->editing === null || ! isset($this->pages[$p]['items'][$this->editing])) {
            return false;
        }
        $item = $this->pages[$p]['items'][$this->editing];
        try {
            if ($this->numbersMode()) {
                $base = $this->insertKeys === [] ? $item : self::withTokens($item, array_values(array_intersect($this->insertKeys, array_column($this->draft['entries'] ?? [], 'key'))));
                $new = $this->editor()->numbersItem($this->account(), $this->draft, $base);
            } else {
                $new = $this->editor()->item($this->account(), $this->draft);
            }
        } catch (ValidationException $e) {
            $this->draftError = collect($e->errors())->flatten()->first();

            return false;
        }
        $this->draftError = null;
        if ($new !== $item) {
            if (($item['type'] ?? null) === 'text' && ($new['blocks'] ?? null) !== ($item['blocks'] ?? null)) {
                $this->rev++;
            }
            $this->pages[$p]['items'][$this->editing] = $new;
            $this->changed();
        }

        return true;
    }

    /** Applies the form and leaves the editor ("done"); a refusal keeps it open with its reason. */
    public function applyEdit(): void
    {
        if ($this->editing === null) {
            return;
        }
        if ($this->tryApply()) {
            $this->finishEdit();
        }
    }

    /** The source of the part of the draft a key belongs to: a card's or live number's own, else the table's or chart's. */
    private function draftSource(?string $key): ?Dataset
    {
        $source = $this->numbersMode()
            ? (preg_match('/\Aentries\.(\d+)\./', (string) $key, $m) === 1 ? ($this->draft['entries'][(int) $m[1]]['source'] ?? '') : '')
            : ($this->draft['source'] ?? '');
        $dataset = DatasetRegistry::find((string) $source);

        return $dataset !== null && isset($this->editor()->sources($this->account())[$dataset->key()]) ? $dataset : null;
    }

    /**
     * A new source resets the fields and conditions; a new row or column field resets its grain, groups and bands; a condition's new
     * field or relation resets its operator and values. Then the form is applied when it is valid.
     */
    public function updatedDraft(mixed $value, ?string $key = null): void
    {
        if ($this->editing === null || ! $this->editable()) {
            return;
        }
        if ($this->numbersMode() && preg_match('/\Aentries\.\d+\./', (string) $key) !== 1) {
            return;
        }
        $dataset = $this->draftSource($key);
        if ($dataset === null) {
            $this->draftError = __('reports_page.edit_not_allowed');

            return;
        }
        $this->draftError = null;
        if ($key === 'source') {
            $this->draft = $this->editor()->withSource($this->draft, $dataset);
        } elseif (preg_match('/\Aentries\.(\d+)\.source\z/', (string) $key, $m) === 1 && isset($this->draft['entries'][(int) $m[1]])) {
            $this->draft['entries'][(int) $m[1]] = $this->editor()->withEntrySource($this->draft['entries'][(int) $m[1]]);
        } elseif (preg_match('/\A(rows|columns|subrows\.\d)\.field\z/', (string) $key, $m) === 1) {
            $this->draft = $this->editor()->withField($this->draft, $m[1], $dataset);
        } elseif (preg_match('/\A((?:entries|measures)\.\d+)\.type\z/', (string) $key, $m) === 1 && is_array(Arr::get($this->draft, $m[1]))) {
            $measure = Arr::get($this->draft, $m[1]);
            // W4: the median reads a number field, recorded / not recorded any field (the table only; the numbers keep their own types).
            $fields = str_starts_with($m[1], 'measures.') ? $this->editor()->fieldsFor($dataset, (string) $measure['type'])
                : (in_array($measure['type'], ReportSpec::FIELD_MEASURES, true) ? $this->editor()->measureFields($dataset) : null);
            if ($fields === null) {
                $measure['field'] = '';
            } elseif (! isset($fields[$measure['field']])) {
                $measure['field'] = (string) array_key_first($fields);
            }
            if (array_key_exists('percent', $measure) && ! ReportItemEditor::percentable($measure['type'])) {
                $measure['percent'] = '';
            }
            Arr::set($this->draft, $m[1], $measure);
        } elseif (preg_match('/\A(.+\.groups\.\d+\.items\.\d+)\.subject\z/', (string) $key, $m) === 1 && is_array(Arr::get($this->draft, $m[1]))) {
            $subject = (string) Arr::get($this->draft, $m[1].'.subject');
            Arr::set($this->draft, $m[1], [...ReportItemEditor::emptyCondition(), 'subject' => $subject, 'op' => $this->editor()->firstOp($dataset, $subject)]);
        }
        $this->tryApply();
    }

    /** The sentence's "show [measure]": a measure of the source ("type" or "type|field"), or "source:key" for a count of another source. */
    public function sentenceMeasure(string $value): void
    {
        if ($this->editing === null || $this->numbersMode() || ! $this->editable()) {
            return;
        }
        if (str_starts_with($value, 'source:')) {
            $this->draft['source'] = substr($value, 7);
            $this->updatedDraft($this->draft['source'], 'source');

            return;
        }
        [$type, $field] = array_pad(explode('|', $value, 2), 2, '');
        $this->draft['measures'][0]['type'] = $type;
        $this->draft['measures'][0]['field'] = $field;
        $this->updatedDraft($type, 'measures.0.type');
    }

    /** The sentence's "for [all / chosen conditions]". */
    public function sentenceScope(string $value): void
    {
        if ($this->editing === null || $this->numbersMode() || ! $this->editable()) {
            return;
        }
        if ($value === 'all') {
            $this->draft = [...$this->draft, 'filters' => [], 'whereOriginal' => null, 'where' => ReportItemEditor::treeDraft(null), 'reset' => true];
            $this->showConditions = false;
            $this->tryApply();

            return;
        }
        $this->showConditions = true;
        if (($this->draft['where']['groups'] ?? []) === []) {
            $this->addCondition('where');
        }
    }

    public function addMeasure(): void
    {
        if ($this->editing !== null && ! $this->numbersMode() && count($this->draft['measures'] ?? []) < ReportSpec::MAX_MEASURES) {
            $this->draft['measures'][] = ReportItemEditor::newMeasure($this->draft['measures']);
            $this->tryApply();
        }
    }

    public function removeMeasure(int $index): void
    {
        if ($this->editing !== null && ! $this->numbersMode() && count($this->draft['measures'] ?? []) > 1 && isset($this->draft['measures'][$index])) {
            array_splice($this->draft['measures'], $index, 1);
            $this->tryApply();
        }
    }

    /** A dimension of the data draft (rows, a row field under them, columns), or null. */
    private function dimensionPath(string $dimension): ?string
    {
        return $this->editing !== null && ! $this->numbersMode() && preg_match(ReportItemEditor::DIMENSION, $dimension) === 1
            && is_array(Arr::get($this->draft, $dimension)) ? $dimension : null;
    }

    public function addBand(string $dimension): void
    {
        $path = $this->dimensionPath($dimension);
        $bands = $path === null ? null : (array) Arr::get($this->draft, $path.'.bands', []);
        if ($bands !== null && count($bands) < ReportSpec::MAX_BANDS) {
            $bands[] = ['from' => '', 'to' => '', 'label' => ''];
            Arr::set($this->draft, $path.'.bands', $bands);
            $this->tryApply();
        }
    }

    public function removeBand(string $dimension, int $index): void
    {
        $path = $this->dimensionPath($dimension);
        $bands = $path === null ? [] : (array) Arr::get($this->draft, $path.'.bands', []);
        if (isset($bands[$index])) {
            array_splice($bands, $index, 1);
            Arr::set($this->draft, $path.'.bands', $bands);
            $this->tryApply();
        }
    }

    /** The value groups back to one row per value. */
    public function clearGroups(string $dimension): void
    {
        $path = $this->dimensionPath($dimension);
        if ($path !== null) {
            Arr::set($this->draft, $path.'.groups', []);
            $this->tryApply();
        }
    }

    /** A new named group of values (its values are then ticked in the form). */
    public function addGroup(string $dimension): void
    {
        $path = $this->dimensionPath($dimension);
        $groups = $path === null ? null : (array) Arr::get($this->draft, $path.'.groups', []);
        if ($groups !== null && count($groups) < ReportSpec::MAX_GROUPS) {
            $groups[] = ['label' => __('reports_page.new_group', ['n' => count($groups) + 1]), 'values' => []];
            Arr::set($this->draft, $path.'.groups', $groups);
            $this->tryApply();
        }
    }

    public function removeGroup(string $dimension, int $index): void
    {
        $path = $this->dimensionPath($dimension);
        $groups = $path === null ? [] : (array) Arr::get($this->draft, $path.'.groups', []);
        if (isset($groups[$index])) {
            array_splice($groups, $index, 1);
            Arr::set($this->draft, $path.'.groups', $groups);
            $this->tryApply();
        }
    }

    /** One more row field under the rows (tables only; a chart keeps one row field). */
    public function addSubrow(): void
    {
        $dataset = $this->editing === null || $this->numbersMode() ? null : $this->draftSource('source');
        if ($dataset !== null && count($this->draft['subrows'] ?? []) < ReportSpec::MAX_SUBROWS) {
            $this->draft['subrows'][] = $this->editor()->newSubrow($this->draft, $dataset);
            $this->tryApply();
        }
    }

    public function removeSubrow(int $index): void
    {
        if ($this->editing !== null && ! $this->numbersMode() && isset($this->draft['subrows'][$index])) {
            array_splice($this->draft['subrows'], $index, 1);
            $this->draft['original']['subrows'] = []; // the levels moved: none of them is the item's own any more
            $this->tryApply();
        }
    }

    /** A condition tree of the draft (the data's or a measure's; a card's or a live number's), or null. */
    private function treePath(string $path): ?string
    {
        if ($this->editing === null || preg_match(ReportItemEditor::TREE, $path) !== 1 || str_starts_with($path, 'entries.') !== $this->numbersMode()) {
            return null;
        }

        return is_array(Arr::get($this->draft, $path)) ? $path : null;
    }

    /** One more condition in a group (no group: a new group of its own). */
    public function addCondition(string $path, ?int $group = null): void
    {
        $path = $this->treePath($path);
        if ($path === null) {
            return;
        }
        $tree = Arr::get($this->draft, $path);
        $tree['groups'] = array_values((array) ($tree['groups'] ?? []));
        if ($group === null || ! isset($tree['groups'][$group])) {
            if (count($tree['groups']) >= Conditions::MAX_GROUPS) {
                return;
            }
            $tree['groups'][] = ['join' => 'and', 'items' => [ReportItemEditor::emptyCondition()]];
        } elseif (count($tree['groups'][$group]['items']) < Conditions::MAX_ITEMS) {
            $tree['groups'][$group]['items'][] = ReportItemEditor::emptyCondition();
        }
        Arr::set($this->draft, $path, $tree);
        if ($path === 'where') {
            $this->showConditions = true;
        }
    }

    public function removeCondition(string $path, int $group, int $index): void
    {
        $path = $this->treePath($path);
        $tree = $path === null ? null : Arr::get($this->draft, $path);
        if (! isset($tree['groups'][$group]['items'][$index])) {
            return;
        }
        array_splice($tree['groups'][$group]['items'], $index, 1);
        if ($tree['groups'][$group]['items'] === []) {
            array_splice($tree['groups'], $group, 1);
        }
        Arr::set($this->draft, $path, $tree);
        $this->tryApply();
    }

    /** A new card, or a new live number with a key of its own. */
    public function addEntry(): void
    {
        $max = ($this->draft['item'] ?? '') === 'cards' ? ReportDefinition::MAX_CARDS : ReportDefinition::MAX_NUMBERS;
        if ($this->editing !== null && $this->numbersMode() && count($this->draft['entries'] ?? []) < $max) {
            $this->draft['entries'][] = $this->editor()->newEntry($this->account(), $this->draft);
            $this->tryApply();
        }
    }

    /** Removes a card or a live number; a live number its text still shows ({{n:key}}) is refused, so the text keeps working. */
    public function removeEntry(int $index): void
    {
        $p = $this->contentPage();
        if ($this->editing === null || ! $this->numbersMode() || $p === null || ! isset($this->draft['entries'][$index])) {
            return;
        }
        $item = $this->pages[$p]['items'][$this->editing] ?? [];
        $key = (string) $this->draft['entries'][$index]['key'];
        if (($item['type'] ?? null) !== 'cards' && $key !== '' && self::numberUsed($item, $key)) {
            $this->draftError = __('reports_page.number_in_use', ['key' => '{{n:'.$key.'}}']);

            return;
        }
        if (($item['type'] ?? null) === 'cards' && count($this->draft['entries']) <= 1) {
            $this->draftError = __('reports_page.cards_count', ['max' => ReportDefinition::MAX_CARDS]);

            return;
        }
        $this->draftError = null;
        array_splice($this->draft['entries'], $index, 1);
        $this->insertKeys = array_values(array_diff($this->insertKeys, [$key]));
        $this->tryApply();
    }

    /** wire:model on titles and texts: empty optional texts are taken out and an empty page title gets one, so the definition stays valid. */
    public function updatedPages(): void
    {
        if (! $this->editable()) {
            return;
        }
        foreach ($this->pages as $i => $page) {
            foreach (['subtitle', ...($page['type'] === 'contents' ? ['title'] : [])] as $optional) {
                if (array_key_exists($optional, $page) && trim((string) $page[$optional]) === '') {
                    unset($this->pages[$i][$optional]);
                }
            }
            if ($page['type'] !== 'contents' && trim((string) ($page['title'] ?? '')) === '') {
                $this->pages[$i]['title'] = $page['type'] === 'cover' ? ($this->name !== '' ? mb_substr($this->name, 0, ReportDefinition::MAX_TITLE) : __('reports_page.new_cover'))
                    : __('reports_page.new_page', ['n' => $i + 1]);
            }
            foreach ($page['items'] ?? [] as $j => $item) {
                if (in_array($item['type'] ?? null, ['table', 'chart'], true) && array_key_exists('title', $item) && trim((string) $item['title']) === '') {
                    unset($this->pages[$i]['items'][$j]['title']);
                }
            }
        }
        $this->changed();
    }

    public function updatedName(): void
    {
        if ($this->editable()) {
            if ($this->templateKey === ReportBasket::KEY && ($this->pages[0]['type'] ?? null) === 'cover' && trim($this->name) !== '') {
                $this->pages[0] = ReportBasket::cover($this->name); // the cover of "my report" says its name and today's date
            }
            $this->changed();
        }
    }

    public function updatedCities(): void
    {
        $this->cities = array_values(array_unique(array_map('intval', array_filter($this->cities, 'is_numeric'))));
        if ($this->editable()) {
            $this->changed();
        }
    }

    public function updatedYearFrom(): void
    {
        if ($this->editable()) {
            $this->changed();
        }
    }

    public function updatedYearTo(): void
    {
        if ($this->editable()) {
            $this->changed();
        }
    }

    // ---------------------------------------------------------------- "table or chart" by a sentence

    /** Opens the sentence box at a place of a page. */
    public function openAsk(int $page, int $at): void
    {
        $this->finishEdit();
        if (! $this->editable() || ($this->pages[$page]['type'] ?? null) !== 'page') {
            return;
        }
        $this->askPage = $page;
        $this->askIndex = max(0, min($at, count($this->pages[$page]['items'])));
        $this->question = '';
        $this->error = null;
        $this->dispatch('report-focus', id: 'rp-ask-input');
    }

    public function closeAsk(): void
    {
        $this->askPage = null;
        $this->askIndex = null;
    }

    /** A ready question of the chips. */
    public function askSuggestion(string $key): void
    {
        if (in_array($key, self::SUGGESTIONS, true)) {
            $this->question = (string) __('reports_page.suggestions.'.$key);
            $this->ask();
        }
    }

    /**
     * The sentence becomes a table (or the chosen kind) at the place of the open box, or a new page at the end; the person then
     * changes its shape or what it shows in place.
     */
    public function ask(): void
    {
        $this->error = null;
        if (! $this->editable()) {
            return;
        }
        if (! in_array($this->questionKind, ReportQuestion::KINDS, true)) {
            $this->questionKind = 'table';
        }
        $answer = app(ReportQuestion::class)->item($this->account(), $this->question, $this->questionKind);
        if ($answer === null) {
            $this->error = __('reports_page.question_not_understood');

            return;
        }
        $item = $answer['item'];
        $p = $this->askPage;
        if ($p !== null && ($this->pages[$p]['type'] ?? null) === 'page' && count($this->pages[$p]['items']) < ReportDefinition::MAX_ITEMS) {
            $at = max(0, min((int) $this->askIndex, count($this->pages[$p]['items'])));
            array_splice($this->pages[$p]['items'], $at, 0, [$item]);
            $this->current = $p;
            $this->rev++;
            $this->changed();
        } elseif ($this->appendPage($item) === null) {
            return;
        }
        $this->closeAsk();
        $this->question = '';
        $this->message = trim(__('reports_page.answer_added').' '.implode(' ', array_values(array_filter((array) ($answer['notes'] ?? []), 'is_string'))));
    }

    // ---------------------------------------------------------------- save, share, delete

    /** @return array{cities: list<int>, year_from: int|string|null, year_to: int|string|null} */
    private function params(): array
    {
        return [
            'cities' => array_values(array_map('intval', $this->cities)),
            'year_from' => trim($this->yearFrom) === '' ? null : trim($this->yearFrom),
            'year_to' => trim($this->yearTo) === '' ? null : trim($this->yearTo),
        ];
    }

    /** The definition to store, print or compute: writing blocks still empty are left out. */
    private function storedPages(): array
    {
        $pages = $this->pages;
        foreach ($pages as $i => $page) {
            if (($page['type'] ?? null) !== 'page') {
                continue;
            }
            $pages[$i]['items'] = array_values(array_filter((array) ($page['items'] ?? []),
                fn ($item) => ($item['type'] ?? null) !== 'text' || self::blocksOf((array) $item) !== []));
        }

        return $pages;
    }

    private function refused(ValidationException $e): void
    {
        $this->message = null;
        $this->error = collect($e->errors())->flatten()->first() ?? __('reports_page.not_saved');
    }

    /** Saves the owner's open report over the version it holds; a save made meanwhile elsewhere refuses it (a conflict). */
    public function save(): void
    {
        if (! $this->editable()) {
            return;
        }
        try {
            $report = $this->store()->update($this->account(), (int) $this->reportId, $this->lockVersion,
                ['name' => $this->name, 'params' => $this->params(), 'pages' => $this->storedPages()]);
        } catch (ValidationException $e) {
            $this->conflict = array_key_exists('lock_version', $e->errors());
            $this->refused($e);

            return;
        }
        $this->lockVersion = (int) $report->lock_version;
        $this->name = (string) $report->name;
        $this->dirty = false;
        $this->conflict = false;
        $this->error = null;
    }

    /** A pending change is saved now (before opening another report or going back to the list). */
    /** True when nothing is left unsaved (or the report is not the viewer's to save). */
    private function flush(): bool
    {
        if (! $this->editable()) {
            return true;
        }
        if ($this->dirty && ! $this->conflict) {
            $this->save();
        }
        if ($this->dirty && $this->error === null) {
            $this->error = __('reports_page.not_saved');
        }

        return ! $this->dirty;
    }

    /** After a conflict: this version is saved over the one saved elsewhere. */
    public function saveOver(): void
    {
        if (! $this->editable() || ! $this->conflict) {
            return;
        }
        $this->lockVersion = (int) $this->store()->open($this->account(), (int) $this->reportId)->report->lock_version;
        $this->conflict = false;
        $this->save();
    }

    /** After a conflict: the version saved elsewhere is opened (this one's changes are dropped). */
    public function reloadSaved(): void
    {
        if ($this->reportId !== null) {
            $this->dirty = false;
            $this->conflict = false;
            $this->openReport($this->reportId);
        }
    }

    /**
     * A copy of the open report: the owner's under the given name (or a free one); someone else's shared report becomes a private copy
     * (ReportStore::copy(), the stored version, only the viewer's cities).
     */
    public function saveAs(): void
    {
        if ($this->reportId === null) {
            return;
        }
        $account = $this->account();
        $name = trim($this->saveAsName);
        try {
            if (! $this->own) {
                $report = $this->store()->copy($account, $this->reportId, $name === '' ? null : $name);
            } else {
                $this->flush();
                // A copy of "my report" is an ordinary report, so it does not take the place of the basket.
                $report = $this->store()->create($account, $name === '' ? $this->freeName($this->name) : $name,
                    $this->templateKey === ReportBasket::KEY ? null : $this->templateKey, $this->params(), $this->storedPages());
            }
        } catch (ValidationException $e) {
            $this->refused($e);

            return;
        }
        $this->saveAsName = '';
        $this->openReport((int) $report->id);
        $this->message = __('reports_page.saved_as', ['name' => $report->name]);
    }

    public function toggleShare(): void
    {
        if (! $this->editable()) {
            return;
        }
        $report = $this->shared ? $this->store()->unshare($this->account(), (int) $this->reportId) : $this->store()->share($this->account(), (int) $this->reportId);
        $this->shared = (bool) $report->is_shared;
        $this->error = null;
        $this->message = __($this->shared ? 'reports_page.shared_on' : 'reports_page.shared_off');
    }

    public function deleteReport(): void
    {
        if (! $this->editable()) {
            return;
        }
        $this->store()->delete($this->account(), (int) $this->reportId);
        $this->dirty = false;
        $this->fresh = null;
        $this->closeReport();
        $this->message = __('reports_page.deleted');
    }

    // ---------------------------------------------------------------- print and files

    /** The report shows figures: not a report whose cities are all outside the viewer's (an empty choice would mean all of theirs). */
    private function hasScope(): bool
    {
        return ! ($this->outOfScope && $this->cities === []);
    }

    public function canExport(): bool
    {
        return $this->reportId !== null && $this->hasScope() && app(ReportComputer::class)->scope($this->account(), $this->params(), export: true)['cities'] !== [];
    }

    /** The saved report by its id when it is saved as shown; otherwise the shown one by a single-use token. */
    public function download(string $format): void
    {
        if (! in_array($format, ReportOutput::FORMATS, true) || $this->reportId === null) {
            return;
        }
        if (! $this->canExport()) {
            $this->error = __('reports_page.no_export');

            return;
        }
        // Not saved (a conflict): the version shown goes out through a token; nothing here is dropped or closed.
        $this->flush();
        $locale = app()->getLocale();
        if (! $this->dirty) {
            $url = route('reports.saved.document', ['locale' => $locale, 'report' => $this->reportId, 'format' => $format]);
        } else {
            try {
                $token = app(ReportOutput::class)->issueToken($this->account(), $format, $this->params(), $this->storedPages(), $this->name);
            } catch (ValidationException $e) {
                $this->refused($e);

                return;
            }
            $url = route('reports.document', ['locale' => $locale, 'token' => $token]);
        }
        if ($format === 'print') {
            $this->dispatch('report-print', url: $url);
        } else {
            $this->redirect($url);
        }
    }

    // ---------------------------------------------------------------- view

    public function pageLabel(array $page): string
    {
        return match ($page['type'] ?? null) {
            'cover' => __('reports_page.page_cover').' — '.($page['title'] ?? ''),
            'contents' => (string) ($page['title'] ?? __('reports_page.contents')),
            default => (string) ($page['title'] ?? ''),
        };
    }

    /** A writing block as HTML: escaped text, "**x**" bold, "{{n:key}}" a live number shown with its value. */
    public static function blocksHtml(array $item, array $values, bool $editable): string
    {
        $inline = function (string $text) use ($values, $editable): string {
            $html = (string) preg_replace('/\*\*(.+?)\*\*/su', '<b>$1</b>', e($text));

            return (string) preg_replace_callback('/\{\{n:([a-z][a-z0-9_]{0,31})\}\}/', fn ($m) => '<span class="rpb-num"'.($editable ? ' contenteditable="false"' : '')
                .' data-key="'.$m[1].'">'.e((string) ($values[$m[1]] ?? '…')).'</span>', $html);
        };
        $html = '';
        $list = false;
        foreach (self::blocksOf($item) as $block) {
            $inner = $inline((string) ($block['text'] ?? ''));
            if (($block['kind'] ?? 'p') === 'li') {
                $html .= ($list ? '' : '<ul>').'<li>'.$inner.'</li>';
                $list = true;

                continue;
            }
            $html .= ($list ? '</ul>' : '').(($block['kind'] ?? 'p') === 'h' ? '<h3>'.$inner.'</h3>' : '<p>'.$inner.'</p>');
            $list = false;
        }

        return $html.($list ? '</ul>' : '');
    }

    /** A note as HTML: escaped text, "{{n:key}}" a live number shown with its value. */
    public static function noteHtml(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{\{n:([a-z][a-z0-9_]{0,31})\}\}/', fn ($m) => '<span class="rpb-num" data-key="'.$m[1].'">'
            .e((string) ($values[$m[1]] ?? '…')).'</span>', e($text));
    }

    /** The choices of the editors: only sources the account reads, fields a report may use and relations whose records it may read. */
    private function editOptions(): ?array
    {
        if ($this->editing === null || $this->draft === []) {
            return null;
        }
        $editor = $this->editor();
        $account = $this->account();
        $sources = $editor->sources($account);
        $used = $this->numbersMode() ? array_column((array) ($this->draft['entries'] ?? []), 'source') : [(string) ($this->draft['source'] ?? '')];
        $bySource = [];
        foreach (array_unique(array_map('strval', $used)) as $key) {
            $dataset = $sources[$key] ?? null;
            if ($dataset === null) {
                continue;
            }
            $values = [];
            if (! $this->numbersMode()) {
                foreach (['rows', 'columns', 'subrows.0', 'subrows.1'] as $dimension) {
                    $field = (string) Arr::get($this->draft, $dimension.'.field', '');
                    if ($field !== '') {
                        $values[$field] = $editor->fieldOptions($dataset, $field);
                    }
                }
            }
            $bySource[$key] = [
                'fields' => $editor->dimensionFields($dataset),
                'types' => $editor->measureTypes($dataset),
                'measureFields' => $editor->measureFields($dataset),
                // W4: a table's values (median, recorded / not recorded too) and the fields each reads.
                'tableTypes' => $tableTypes = $editor->tableTypes($dataset),
                'typeFields' => array_filter(array_combine($tableTypes, array_map(fn ($t) => $editor->fieldsFor($dataset, $t), $tableTypes)), fn ($f) => $f !== null),
                'conditionFields' => $editor->conditionFields($dataset),
                'relations' => $editor->relations($account, $dataset),
                'relationChoices' => fn (string $key) => $editor->relationChoices($dataset, $key),
                'values' => $values,
            ];
        }
        $main = $bySource[(string) ($this->draft['source'] ?? '')] ?? null;

        return [
            // A search type a main source covers stays choosable only where a saved report already uses it (DatasetRegistry::UNLISTED).
            'sources' => array_map(fn ($d) => $d->label(), array_filter($sources,
                fn ($key) => DatasetRegistry::listed($key) || in_array($key, array_map('strval', $used), true), ARRAY_FILTER_USE_KEY)),
            'bySource' => $bySource,
            'fields' => $main['fields'] ?? [],
            'types' => $main['types'] ?? [],
            'measureFields' => $main['measureFields'] ?? [],
            'tableTypes' => $main['tableTypes'] ?? [],
            'typeFields' => $main['typeFields'] ?? [],
        ];
    }

    /**
     * The figures of the open report: each table, chart or cards item, and each group of live numbers of a text or note, is one
     * probe (a page of its own; each live number as a note), so its HTML or values are found by their page.
     *
     * @return list<array{0: array<string, mixed>, 1: string, 2: string, 3: list<string>}> [probe page, item|numbers, "p.j", number keys]
     */
    private function probes(): array
    {
        $probes = [];
        foreach ($this->pages as $p => $page) {
            if (($page['type'] ?? null) !== 'page') {
                continue;
            }
            foreach ($page['items'] as $j => $item) {
                $type = $item['type'] ?? null;
                if (in_array($type, ['table', 'chart', 'cards'], true)) {
                    $probes[] = [['type' => 'page', 'title' => 'x', 'items' => [$item]], 'item', "{$p}.{$j}", []];
                } elseif (in_array($type, ['text', 'note'], true) && ! empty($item['numbers'])) {
                    foreach (array_chunk((array) $item['numbers'], ReportDefinition::MAX_ITEMS) as $chunk) {
                        $notes = array_map(fn ($n) => ['type' => 'note', 'text' => '{{n:'.$n['key'].'}}', 'numbers' => [$n]], $chunk);
                        $probes[] = [['type' => 'page', 'title' => 'x', 'items' => $notes], 'numbers', "{$p}.{$j}", array_column($chunk, 'key')];
                    }
                }
            }
        }

        return $probes;
    }

    private static function figureHash(string $base, array $probe): string
    {
        return md5($base.json_encode([$probe[0], $probe[1], $probe[3]]));
    }

    /**
     * The figures of the open report as far as they are already computed (nothing is computed here, so the screen never waits for
     * a figure): the rest is "pending" (loaded one by one by the browser through loadFigure()) or "failed" (with its reason).
     *
     * X8.5b: a computed figure is kept for a few minutes under its own definition, the report's cities and years as they apply to
     * this account, the account's grants and the language, so text, titles, order and new blocks cost no data query, and one account
     * never gets another's figures (the account id and its grants are part of the key; a change of grants is a new key).
     *
     * @return array{css: string, items: array<string, string>, numbers: array<string, array<string, string>>,
     *     pending: array<string, list<array{hash: string, kind: string}>>, failed: array<string, list<array{hash: string, kind: string, message: string}>>}
     */
    private function figures(WebAccount $account, string $locale): array
    {
        $out = ['css' => '', 'items' => [], 'numbers' => [], 'pending' => [], 'failed' => []];
        $probes = $this->probes();
        if ($probes === []) {
            return $out;
        }
        $base = $this->figureBase($account, $locale);
        $out['css'] = (string) Cache::get(self::FIGURE_CACHE.'css:'.$locale, '');
        foreach ($probes as $probe) {
            [, $kind, $key] = $probe;
            $hash = self::figureHash($base, $probe);
            $hit = Cache::get(self::FIGURE_CACHE.$hash);
            if ($hit !== null) {
                $kind === 'item' ? $out['items'][$key] = (string) $hit : $out['numbers'][$key] = [...($out['numbers'][$key] ?? []), ...(array) $hit];
            } elseif (isset($this->failedFigures[$hash])) {
                $out['failed'][$key][] = ['hash' => $hash, 'kind' => $kind, 'message' => $this->failedFigures[$hash]];
            } else {
                $out['pending'][$key][] = ['hash' => $hash, 'kind' => $kind];
            }
        }

        return $out;
    }

    /**
     * One pending figure, computed now (asked by the browser, one at a time, in page order) under a time limit of FIGURE_SECONDS,
     * and kept in the cache. Returns its HTML (a table, chart or cards) or its values (live numbers); the page is not drawn again,
     * so the writing blocks keep their text, focus and caret. A figure that takes too long or is refused is shown with its reason
     * and a "try again" button, and is not asked for again by itself.
     *
     * @return array{hash: string, status: string, kind?: string, value?: string|array<string, string>, css?: string}
     */
    public function loadFigure(string $hash): array
    {
        if (! $this->mustRender && ! $this->dirty) {
            $this->skipRender();
        }
        $gone = ['hash' => $hash, 'status' => 'gone'];
        if (preg_match('/\A[a-f0-9]{32}\z/', $hash) !== 1 || $this->reportId === null || ! $this->hasScope() || isset($this->failedFigures[$hash])) {
            return $gone;
        }
        $account = $this->account();
        $locale = app()->getLocale();
        $base = $this->figureBase($account, $locale);
        $probe = collect($this->probes())->first(fn ($probe) => self::figureHash($base, $probe) === $hash);
        if ($probe === null) {
            return $gone;
        }
        [$page, $kind, , $keys] = $probe;
        $cssKey = self::FIGURE_CACHE.'css:'.$locale;
        $value = Cache::get(self::FIGURE_CACHE.$hash);
        if ($value === null) {
            try {
                [$value, $css] = $this->withTimeLimit(fn () => $this->computeFigure($account, $locale, $page, $kind, $keys));
                if ($this->stopped) {
                    // The computer turns a stopped statement into a "could not be computed" note: not a result to keep.
                    return $this->figureFailed($hash, __('reports_page.figure_slow'));
                }
            } catch (QueryException $e) {
                if (! self::timedOut($e)) {
                    throw $e;
                }

                return $this->figureFailed($hash, __('reports_page.figure_slow'));
            } catch (ValidationException $e) {
                return $this->figureFailed($hash, (string) (collect($e->errors())->flatten()->first() ?? __('reports_page.preview_failed')));
            }
            Cache::put(self::FIGURE_CACHE.$hash, $value, now()->addMinutes(self::FIGURE_MINUTES));
            if ($css !== '') {
                Cache::put($cssKey, $css, now()->addMinutes(self::FIGURE_MINUTES));
            }
        }

        return ['hash' => $hash, 'status' => 'done', 'kind' => $kind, 'value' => $value, 'css' => (string) Cache::get($cssKey, '')];
    }

    /** "Try again" on a figure that took too long or was refused: it is pending again (and the browser asks for it). */
    public function retryFigure(string $hash): void
    {
        unset($this->failedFigures[$hash]);
    }

    /** @return array{hash: string, status: string} the figure is shown with its reason (the page is drawn again for it) */
    private function figureFailed(string $hash, string $message): array
    {
        $this->failedFigures[$hash] = $message;
        $this->mustRender = true;
        \Livewire\store($this)->set('skipRender', false);

        return ['hash' => $hash, 'status' => 'failed'];
    }

    /** @return array{0: string|array<string, string>, 1: string} the item's HTML or the numbers' values, and the report styles */
    private function computeFigure(WebAccount $account, string $locale, array $page, string $kind, array $keys): array
    {
        $output = app(ReportOutput::class);
        $document = $output->preview($account, $this->params(), [$page], $locale, $this->name);
        $html = $output->screenHtml($account, $document);
        $css = preg_match('~<style>(.*?)</style>~s', $html, $style) === 1 ? $style[1] : '';
        if ($kind === 'item') {
            return [preg_match('~<div class="rd-elements">(.*?)</div><footer class="rd-footer">~s', $html, $found) === 1 ? $found[1] : '', $css];
        }
        $values = [];
        $content = $document->pages[0] ?? null;
        foreach ($content instanceof ContentPage ? $content->elements : [] as $e => $element) {
            if ($element instanceof Note && isset($keys[$e])) {
                $values[$keys[$e]] = $element->text;
            }
        }

        return [$values, $css];
    }

    /** The last figure run here hit the time limit (it ran for the whole limit, so the database stopped its statement). */
    private bool $stopped = false;

    /** The time limit of a figure of the screen, in seconds (config reports.figure_seconds, else FIGURE_SECONDS). */
    private static function figureSeconds(): float
    {
        return max(0.5, (float) config('reports.figure_seconds', self::FIGURE_SECONDS));
    }

    /**
     * Runs a figure with the statement time limit of the screen (MySQL 5.7.8+ MAX_EXECUTION_TIME for SELECTs, MariaDB
     * max_statement_time; none on SQLite), and always puts the session's own limit back, so files and other work are not limited.
     * ReportComputer turns a failed query into a "could not be computed" note instead of throwing, so a stop is recognised by the
     * time the figure took: the whole limit.
     */
    private function withTimeLimit(callable $run): mixed
    {
        $seconds = self::figureSeconds();
        $db = DB::connection();
        $reset = null;
        if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            try {
                $maria = $db->getDriverName() === 'mariadb' || str_contains((string) $db->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), 'MariaDB');
                if ($maria) {
                    $old = (float) ($db->selectOne('select @@session.max_statement_time as v')->v ?? 0);
                    $db->statement('SET SESSION max_statement_time = '.$seconds);
                    $reset = 'SET SESSION max_statement_time = '.$old;
                } else {
                    $old = (int) ($db->selectOne('select @@session.max_execution_time as v')->v ?? 0);
                    $db->statement('SET SESSION MAX_EXECUTION_TIME = '.(int) round($seconds * 1000));
                    $reset = 'SET SESSION MAX_EXECUTION_TIME = '.$old;
                }
            } catch (QueryException) {
                $reset = null; // a server without the setting: no limit
            }
        }
        $start = microtime(true);
        try {
            return $run();
        } finally {
            $this->stopped = microtime(true) - $start >= $seconds * 0.95;
            if ($reset !== null) {
                $db->statement($reset);
            }
        }
    }

    /** The statement was stopped by the time limit (MySQL 3024, MariaDB 1969). */
    private static function timedOut(QueryException $e): bool
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $text = strtolower($e->getMessage());

        return in_array($code, [3024, 1969], true) || str_contains($text, 'maximum statement execution time') || str_contains($text, 'max_statement_time');
    }

    /**
     * What every figure of this report depends on besides its own definition: the account, whether it is still enabled, every grant
     * it holds (cities and capabilities, which decide the cities each source covers), the cities and years in effect and the language.
     */
    private function figureBase(WebAccount $account, string $locale): string
    {
        $grants = DB::table('account_city_capabilities')->where('account_id', $account->getKey())->whereNull('revoked_at')
            ->orderBy('city_id')->orderBy('capability')->get(['city_id', 'capability'])->map(fn ($g) => $g->city_id.':'.$g->capability)->all();
        $enabled = WebAccount::query()->whereKey($account->getKey())->whereNull('disabled_at')->exists();

        return (string) json_encode([$account->getKey(), $enabled, $grants, app(ReportComputer::class)->scope($account, $this->params()), $locale]);
    }

    /** @return array{sources: array<string, string>, fields: array<string, string>} the choices of "start from scratch" */
    private function scratch(): array
    {
        $sources = $this->scratchSources();
        if (! isset($sources[$this->scratchSource])) {
            $this->scratchSource = (string) array_key_first($sources);
        }
        $fields = isset($sources[$this->scratchSource]) ? array_map(fn (array $f) => $f['label'], $this->scratchFields($sources[$this->scratchSource])) : [];
        if (! isset($fields[$this->scratchBy])) {
            $this->scratchBy = (string) array_key_first($fields);
        }

        return ['sources' => array_map(fn (Dataset $d) => $d->label(), $sources), 'fields' => $fields];
    }

    /** The list's rows with what they may download (reports.export in a city the report covers for the viewer). */
    private function listRows(WebAccount $account): array
    {
        $list = $this->store()->list($account);
        $ids = $list['own']->pluck('id')->merge($list['shared']->pluck('id'))->all();
        $params = Report::query()->whereIn('id', $ids ?: [0])->get(['id', 'params'])->mapWithKeys(fn ($r) => [(int) $r->id => (array) $r->params]);
        // The cities the viewer may export from (ReportOutput checks the same again when the file is asked for).
        $exporting = app(ReportComputer::class)->scope($account, [], export: true)['cities'];
        $exportable = function ($report) use ($params, $exporting): bool {
            $named = array_map('intval', (array) ($params[(int) $report->id]['cities'] ?? []));

            return $named === [] ? $exporting !== [] : array_intersect($named, $exporting) !== [];
        };

        return [
            'own' => $list['own']->map(fn ($r) => ['report' => $r, 'export' => $exportable($r)])->all(),
            'shared' => $list['shared']->map(fn ($r) => ['report' => $r, 'export' => $exportable($r)])->all(),
        ];
    }

    public function render(): View
    {
        if ($this->dirty && $this->editable() && ! $this->conflict) {
            $this->save(); // the owner's changes are saved when the request that made them ends
        }
        $account = $this->account();
        $locale = app()->getLocale();
        if ($this->reportId === null) {
            return view('livewire.reports-page', ['open' => false, ...($this->mine ? [] : ['rows' => $this->listRows($account), 'questions' => ReadyReports::bySubject($account), 'scratch' => $this->scratch()])]);
        }

        $figures = ['css' => '', 'items' => [], 'numbers' => [], 'pending' => [], 'failed' => []];
        $previewError = null;
        if ($this->hasScope()) {
            $figures = $this->figures($account, $locale); // only figures already computed; the rest follow through loadFigure()
        } else {
            $previewError = __('reports_page.out_of_scope');
        }
        $allowedCities = $this->store()->cities($account);
        $en = $locale === 'en';

        return view('livewire.reports-page', [
            'open' => true,
            'cityOptions' => DB::table('cities')->whereIn('id', $allowedCities ?: [0])->orderBy('id')->get(['id', 'name_ar', 'name_en'])
                ->mapWithKeys(fn ($c) => [(int) $c->id => $en && (string) $c->name_en !== '' ? $c->name_en : $c->name_ar])->all(),
            'figures' => $figures,
            'previewError' => $previewError,
            'editable' => $this->editable(),
            'scratch' => $this->editable() ? $this->scratch() : null,
            'canExport' => $this->canExport(),
            'editOptions' => $this->editOptions(),
            'paramsKey' => substr(md5((string) json_encode($this->params())), 0, 8),
        ]);
    }
}
