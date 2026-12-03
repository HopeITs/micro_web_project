<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Reports\Builder\ReportComputer;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Builder\ReportQuestion;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ReportSpec;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * X6.3 R3 + R4b: the "Reports" page of Data & reports (docs/planning/x6-simple-ui/reports-plan.md §2–§3, README T3).
 *
 * The page edits a report DEFINITION (ReportDefinition: pages of cover / contents / page with section, text, note, cards, table and
 * chart items; data definitions only) and shows it computed for the viewer (ReportOutput::previewHtml(): the viewer's cities and
 * capabilities, checked per city at compute time). A one-sentence question adds a table or chart (ReportQuestion, the local ask
 * parser). Parameters: cities and request years. Print (landscape A4) and PowerPoint, Word and Excel come from ReportOutput (saved:
 * by id; unsaved or changed: a single-use token), each audited. Save, save as / copy, share / unshare and delete go through
 * ReportStore and its approved rules: the owner alone changes, shares and deletes; a shared report is read-only for others (their
 * own cities' numbers) and they may copy it; text holding a national or mobile number is refused; a stale save is refused
 * (lock_version). Single pivots stay saved views of the workspace.
 */
class ReportsPage extends Component
{
    #[Locked]
    public ?int $reportId = null;

    #[Locked]
    public int $lockVersion = 0;

    /** The viewer owns the open report (or it is not saved yet): it may edit, save, share and delete it. */
    #[Locked]
    public bool $own = true;

    #[Locked]
    public bool $shared = false;

    #[Locked]
    public ?string $owner = null;

    #[Locked]
    public ?string $templateKey = null;

    /** A saved report naming only cities the viewer may not see: no figures until cities of the viewer's own are chosen. */
    #[Locked]
    public bool $outOfScope = false;

    public string $name = '';

    /** @var list<array<string, mixed>> the definition being edited */
    public array $pages = [];

    /** @var list<int|string> */
    public array $cities = [];

    public string $yearFrom = '';

    public string $yearTo = '';

    public int $current = 0;

    public string $question = '';

    public string $questionKind = 'table';

    /** @var array{item: array<string, mixed>, notes: list<string>}|null the question's table or chart, waiting to be added */
    public ?array $answer = null;

    public string $saveAsName = '';

    public bool $dirty = false;

    /** X6.3 R3c: the table or chart of the current page being edited (its index), and its form (ReportItemEditor::draft()). */
    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $draft = [];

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

    public function mount(): void
    {
        abort_unless($this->store()->allowed($this->account()), 403);
        $id = request()->query('r');
        if (is_string($id) && preg_match('/\A\d{1,9}\z/', $id) === 1) {
            $this->openReport((int) $id);
        } else {
            $this->startTemplate('blank');
        }
        $this->takeIncoming(request()->query('add'));
    }

    /**
     * X6.4 "Add to a document" on the quick summary: its table or chart waits here as an answer to add (the same panel as a question's
     * answer). The item was built and checked by ExplorePage::addToDocument and kept in this session under a random token.
     */
    private function takeIncoming(mixed $token): void
    {
        if (! is_string($token) || preg_match('/\A[A-Za-z0-9]{16}\z/', $token) !== 1) {
            return;
        }
        $incoming = session(ExplorePage::DOCUMENT_KEY, [])[$token] ?? null;
        if (! is_array($incoming) || ! is_array($incoming['item'] ?? null) || ! $this->editable()) {
            return;
        }
        $item = $incoming['item'];
        $this->questionKind = ($item['type'] ?? '') === 'chart' && in_array($item['chart'] ?? '', ReportQuestion::KINDS, true) ? $item['chart'] : 'table';
        $this->answer = ['item' => $item, 'notes' => array_values(array_filter((array) ($incoming['notes'] ?? []), 'is_string'))];
    }

    /** The open report may be changed here: a new one, or the viewer's own. */
    public function editable(): bool
    {
        return $this->reportId === null || $this->own;
    }

    private function changed(): void
    {
        $this->dirty = true;
        $this->message = null;
        $this->error = null;
    }

    // ---------------------------------------------------------------- open / new

    public function startTemplate(string $key): void
    {
        if (! in_array($key, ReportTemplates::KEYS, true)) {
            return;
        }
        $template = ReportTemplates::make($key, app()->getLocale());
        $this->reportId = null;
        $this->lockVersion = 0;
        $this->own = true;
        $this->shared = false;
        $this->owner = null;
        $this->templateKey = $template['template_key'];
        $this->cancelEdit();
        $this->outOfScope = false;
        $this->name = $template['name'];
        $this->pages = $template['pages'];
        $this->cities = [];
        $this->yearFrom = $this->yearTo = '';
        $this->current = 0;
        $this->answer = null;
        $this->dirty = false;
        $this->message = $this->error = null;
    }

    public function openReport(int|string $id): void
    {
        if (! is_int($id) && preg_match('/\A\d{1,9}\z/', $id) !== 1) {
            return;
        }
        $opened = $this->store()->open($this->account(), (int) $id);
        $report = $opened->report;
        $this->reportId = (int) $report->id;
        $this->lockVersion = (int) $report->lock_version;
        $this->own = $opened->own;
        $this->shared = (bool) $report->is_shared;
        $this->owner = $opened->own ? null : (string) $report->account?->username;
        $this->templateKey = $report->template_key;
        $this->cancelEdit();
        $this->outOfScope = $opened->outOfScope;
        $this->name = (string) $report->name;
        $this->pages = array_values((array) $report->pages);
        $this->cities = array_map('intval', $opened->params['cities'] ?? []);
        $this->yearFrom = (string) ($opened->params['year_from'] ?? '');
        $this->yearTo = (string) ($opened->params['year_to'] ?? '');
        $this->current = 0;
        $this->answer = null;
        $this->dirty = false;
        $this->error = null;
        $this->message = match (true) {
            $opened->outOfScope => __('reports_page.out_of_scope'),
            $opened->citiesDropped > 0 => __('reports_page.cities_dropped', ['count' => $opened->citiesDropped]),
            default => null,
        };
    }

    // ---------------------------------------------------------------- pages

    public function selectPage(int $index): void
    {
        $this->cancelEdit();
        if (isset($this->pages[$index])) {
            $this->current = $index;
        }
    }

    public function addPage(?string $type = 'page'): void
    {
        if (! $this->editable() || count($this->pages) >= ReportDefinition::MAX_PAGES) {
            return;
        }
        $page = match ($type) {
            'cover' => ['type' => 'cover', 'title' => $this->name !== '' ? mb_substr($this->name, 0, 200) : __('reports_page.new_cover')],
            'contents' => ['type' => 'contents', 'title' => __('reports_page.contents')],
            default => ['type' => 'page', 'title' => __('reports_page.new_page', ['n' => count($this->pages) + 1]), 'items' => []],
        };
        array_splice($this->pages, $this->current + 1, 0, [$page]);
        $this->current = min($this->current + 1, count($this->pages) - 1);
        $this->changed();
    }

    public function removePage(int $index): void
    {
        $this->cancelEdit();
        if (! $this->editable() || ! isset($this->pages[$index]) || count($this->pages) <= 1) {
            return;
        }
        array_splice($this->pages, $index, 1);
        $this->current = max(0, min($this->current, count($this->pages) - 1));
        $this->changed();
    }

    public function movePage(int $index, int $delta): void
    {
        $this->cancelEdit();
        $to = $index + ($delta < 0 ? -1 : 1);
        if (! $this->editable() || ! isset($this->pages[$index], $this->pages[$to])) {
            return;
        }
        [$this->pages[$index], $this->pages[$to]] = [$this->pages[$to], $this->pages[$index]];
        $this->current = $to;
        $this->changed();
    }

    // ---------------------------------------------------------------- items of the current page

    private function contentPage(): ?int
    {
        return ($this->pages[$this->current]['type'] ?? null) === 'page' ? $this->current : null;
    }

    public function addItem(string $type): void
    {
        $p = $this->contentPage();
        if (! $this->editable() || $p === null || count($this->pages[$p]['items']) >= ReportDefinition::MAX_ITEMS) {
            return;
        }
        $item = match ($type) {
            'section' => ['type' => 'section', 'title' => __('reports_page.new_section')],
            'text' => ['type' => 'text', 'paragraphs' => [__('reports_page.new_text')]],
            'note' => ['type' => 'note', 'text' => __('reports_page.new_note')],
            default => null,
        };
        if ($item !== null) {
            $this->pages[$p]['items'][] = $item;
            $this->changed();
        }
    }

    public function removeItem(int $index): void
    {
        $this->cancelEdit();
        $p = $this->contentPage();
        if (! $this->editable() || $p === null || ! isset($this->pages[$p]['items'][$index])) {
            return;
        }
        array_splice($this->pages[$p]['items'], $index, 1);
        $this->changed();
    }

    public function moveItem(int $index, int $delta): void
    {
        $this->cancelEdit();
        $p = $this->contentPage();
        $to = $index + ($delta < 0 ? -1 : 1);
        if (! $this->editable() || $p === null || ! isset($this->pages[$p]['items'][$index], $this->pages[$p]['items'][$to])) {
            return;
        }
        $items = &$this->pages[$p]['items'];
        [$items[$index], $items[$to]] = [$items[$to], $items[$index]];
        $this->changed();
    }

    /** The paragraphs (or bullets) of a text item from one text box, one per line. */
    public function setLines(int $index, string $part, string $value): void
    {
        $p = $this->contentPage();
        if (! $this->editable() || $p === null || ($this->pages[$p]['items'][$index]['type'] ?? null) !== 'text' || ! in_array($part, ['paragraphs', 'bullets'], true)) {
            return;
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', mb_substr($value, 0, 20000)) ?: []), fn ($l) => $l !== ''));
        if ($lines === []) {
            unset($this->pages[$p]['items'][$index][$part]);
        } else {
            $this->pages[$p]['items'][$index][$part] = $lines;
        }
        $this->changed();
    }

    // ---------------------------------------------------------------- editing a table or chart (X6.3 R3c)

    private function editor(): ReportItemEditor
    {
        return app(ReportItemEditor::class);
    }

    public function editItem(int $index): void
    {
        $p = $this->contentPage();
        $item = $p === null ? null : ($this->pages[$p]['items'][$index] ?? null);
        if (! $this->editable() || ! in_array($item['type'] ?? null, ['table', 'chart'], true)) {
            return;
        }
        $this->editing = $index;
        $this->draft = $this->editor()->draft($item);
        $this->draftError = null;
    }

    /** X5.8: the cards of a cards item, or the live numbers ({{n:key}}) of a text or note. */
    public function editNumbers(int $index): void
    {
        $p = $this->contentPage();
        $item = $p === null ? null : ($this->pages[$p]['items'][$index] ?? null);
        if (! $this->editable() || ! (in_array($item['type'] ?? null, ['text', 'note'], true) || (($item['type'] ?? null) === 'cards' && isset($item['cards'])))) {
            return;
        }
        $this->editing = $index;
        $this->draft = $this->editor()->numbersDraft($item);
        $this->draftError = null;
    }

    public function cancelEdit(): void
    {
        $this->editing = null;
        $this->draft = [];
        $this->draftError = null;
    }

    private function numbersMode(): bool
    {
        return ($this->draft['mode'] ?? null) === 'numbers';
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
     * field or relation resets its operator and values.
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
            if (! in_array($measure['type'], ReportSpec::FIELD_MEASURES, true)) {
                $measure['field'] = '';
            } elseif ($measure['field'] === '') {
                $measure['field'] = (string) array_key_first($this->editor()->measureFields($dataset));
            }
            if (array_key_exists('percent', $measure) && ! ReportItemEditor::percentable($measure['type'])) {
                $measure['percent'] = '';
            }
            Arr::set($this->draft, $m[1], $measure);
        } elseif (preg_match('/\A(.+\.groups\.\d+\.items\.\d+)\.subject\z/', (string) $key, $m) === 1 && is_array(Arr::get($this->draft, $m[1]))) {
            $subject = (string) Arr::get($this->draft, $m[1].'.subject');
            Arr::set($this->draft, $m[1], [...ReportItemEditor::emptyCondition(), 'subject' => $subject, 'op' => $this->editor()->firstOp($dataset, $subject)]);
        }
    }

    public function addMeasure(): void
    {
        if ($this->editing !== null && ! $this->numbersMode() && count($this->draft['measures'] ?? []) < ReportSpec::MAX_MEASURES) {
            $this->draft['measures'][] = ReportItemEditor::newMeasure($this->draft['measures']);
        }
    }

    public function removeMeasure(int $index): void
    {
        if ($this->editing !== null && ! $this->numbersMode() && count($this->draft['measures'] ?? []) > 1 && isset($this->draft['measures'][$index])) {
            array_splice($this->draft['measures'], $index, 1);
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
        }
    }

    public function removeBand(string $dimension, int $index): void
    {
        $path = $this->dimensionPath($dimension);
        $bands = $path === null ? [] : (array) Arr::get($this->draft, $path.'.bands', []);
        if (isset($bands[$index])) {
            array_splice($bands, $index, 1);
            Arr::set($this->draft, $path.'.bands', $bands);
        }
    }

    /** The value groups back to one row per value. */
    public function clearGroups(string $dimension): void
    {
        $path = $this->dimensionPath($dimension);
        if ($path !== null) {
            Arr::set($this->draft, $path.'.groups', []);
        }
    }

    /** X5.8: a new named group of values (its values are then ticked in the form). */
    public function addGroup(string $dimension): void
    {
        $path = $this->dimensionPath($dimension);
        $groups = $path === null ? null : (array) Arr::get($this->draft, $path.'.groups', []);
        if ($groups !== null && count($groups) < ReportSpec::MAX_GROUPS) {
            $groups[] = ['label' => __('reports_page.new_group', ['n' => count($groups) + 1]), 'values' => []];
            Arr::set($this->draft, $path.'.groups', $groups);
        }
    }

    public function removeGroup(string $dimension, int $index): void
    {
        $path = $this->dimensionPath($dimension);
        $groups = $path === null ? [] : (array) Arr::get($this->draft, $path.'.groups', []);
        if (isset($groups[$index])) {
            array_splice($groups, $index, 1);
            Arr::set($this->draft, $path.'.groups', $groups);
        }
    }

    /** X5.7: one more row field under the rows (tables only; a chart keeps one row field). */
    public function addSubrow(): void
    {
        $dataset = $this->editing === null || $this->numbersMode() ? null : $this->draftSource('source');
        if ($dataset !== null && count($this->draft['subrows'] ?? []) < ReportSpec::MAX_SUBROWS) {
            $this->draft['subrows'][] = $this->editor()->newSubrow($this->draft, $dataset);
        }
    }

    public function removeSubrow(int $index): void
    {
        if ($this->editing !== null && ! $this->numbersMode() && isset($this->draft['subrows'][$index])) {
            array_splice($this->draft['subrows'], $index, 1);
            $this->draft['original']['subrows'] = []; // the levels moved: none of them is the item's own any more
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

    /** X5.7: one more condition in a group (no group: a new group of its own). */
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
    }

    /** X5.8: a new card, or a new live number with a key of its own. */
    public function addEntry(): void
    {
        $max = ($this->draft['item'] ?? '') === 'cards' ? ReportDefinition::MAX_CARDS : ReportDefinition::MAX_NUMBERS;
        if ($this->editing !== null && $this->numbersMode() && count($this->draft['entries'] ?? []) < $max) {
            $this->draft['entries'][] = $this->editor()->newEntry($this->account(), $this->draft);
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
        if (($item['type'] ?? null) !== 'cards' && $key !== '' && ReportItemEditor::numberInUse($item, $key)) {
            $this->draftError = __('reports_page.number_in_use', ['key' => '{{n:'.$key.'}}']);

            return;
        }
        if (($item['type'] ?? null) === 'cards' && count($this->draft['entries']) <= 1) {
            $this->draftError = __('reports_page.cards_count', ['max' => ReportDefinition::MAX_CARDS]);

            return;
        }
        $this->draftError = null;
        array_splice($this->draft['entries'], $index, 1);
    }

    /** Checks the form (sources, fields and relations the account may use, then ReportDefinition) and only then replaces the item. */
    public function applyEdit(): void
    {
        $p = $this->contentPage();
        if (! $this->editable() || $p === null || $this->editing === null || ! isset($this->pages[$p]['items'][$this->editing])) {
            $this->cancelEdit();

            return;
        }
        try {
            $item = $this->numbersMode()
                ? $this->editor()->numbersItem($this->account(), $this->draft, $this->pages[$p]['items'][$this->editing])
                : $this->editor()->item($this->account(), $this->draft);
        } catch (ValidationException $e) {
            $this->draftError = collect($e->errors())->flatten()->first();

            return;
        }
        $this->pages[$p]['items'][$this->editing] = $item;
        $this->cancelEdit();
        $this->changed();
    }

    /** wire:model on titles and texts: empty optional texts are taken out, so the definition stays valid. */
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
        $this->changed();
    }

    public function updatedCities(): void
    {
        $this->cities = array_values(array_unique(array_map('intval', array_filter($this->cities, 'is_numeric'))));
        $this->changed();
    }

    public function updatedYearFrom(): void
    {
        $this->changed();
    }

    public function updatedYearTo(): void
    {
        $this->changed();
    }

    // ---------------------------------------------------------------- question

    public function ask(): void
    {
        $this->answer = null;
        $this->error = null;
        if (! in_array($this->questionKind, ReportQuestion::KINDS, true)) {
            $this->questionKind = 'table';
        }
        $answer = app(ReportQuestion::class)->item($this->account(), $this->question, $this->questionKind);
        if ($answer === null) {
            $this->error = __('reports_page.question_not_understood');

            return;
        }
        $this->answer = $answer;
    }

    /** Changes the kind of the waiting answer (table, bars, horizontal bars, pie) without asking again. */
    public function updatedQuestionKind(): void
    {
        if (! in_array($this->questionKind, ReportQuestion::KINDS, true)) {
            $this->questionKind = 'table';
        }
        if ($this->answer !== null) {
            $item = $this->answer['item'];
            $this->answer['item'] = $this->questionKind === 'table'
                ? array_filter(['type' => 'table', 'title' => $item['title'] ?? null, 'data' => $item['data']], fn ($v) => $v !== null)
                : array_filter(['type' => 'chart', 'chart' => $this->questionKind, 'title' => $item['title'] ?? null, 'data' => $item['data']], fn ($v) => $v !== null);
        }
    }

    /** Adds the answer to the current page, or as a new page of its own. */
    public function addAnswer(bool $newPage): void
    {
        if (! $this->editable() || $this->answer === null) {
            return;
        }
        $item = $this->answer['item'];
        $p = $this->contentPage();
        if ($newPage || $p === null || count($this->pages[$p]['items']) >= ReportDefinition::MAX_ITEMS) {
            if (count($this->pages) >= ReportDefinition::MAX_PAGES) {
                $this->error = __('report_saved.errors.pages', ['max' => ReportDefinition::MAX_PAGES]);

                return;
            }
            array_splice($this->pages, $this->current + 1, 0, [['type' => 'page', 'title' => (string) ($item['title'] ?? __('reports_page.new_page', ['n' => count($this->pages) + 1])), 'items' => [$item]]]);
            $this->current++;
        } else {
            $this->pages[$p]['items'][] = $item;
        }
        $this->answer = null;
        $this->question = '';
        $this->changed();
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

    private function refused(ValidationException $e): void
    {
        $this->message = null;
        $this->error = collect($e->errors())->flatten()->first() ?? __('reports_page.not_saved');
    }

    public function save(): void
    {
        if (! $this->editable()) {
            return;
        }
        $account = $this->account();
        try {
            if ($this->reportId === null) {
                $report = $this->store()->create($account, $this->name, $this->templateKey, $this->params(), $this->pages);
                $this->reportId = (int) $report->id;
                $this->own = true;
            } else {
                $report = $this->store()->update($account, $this->reportId, $this->lockVersion,
                    ['name' => $this->name, 'params' => $this->params(), 'pages' => $this->pages]);
            }
        } catch (ValidationException $e) {
            $this->refused($e);

            return;
        }
        $this->lockVersion = (int) $report->lock_version;
        $this->name = (string) $report->name;
        $this->dirty = false;
        $this->error = null;
        $this->message = __('reports_page.saved');
    }

    /**
     * Save as: the edited report under a new name (the viewer's own copy). On someone else's shared report: a private copy of it
     * (ReportStore::copy(), the stored version, only the viewer's cities).
     */
    public function saveAs(): void
    {
        $account = $this->account();
        $name = trim($this->saveAsName);
        try {
            if ($this->reportId !== null && ! $this->own) {
                $report = $this->store()->copy($account, $this->reportId, $name === '' ? null : $name);
            } else {
                $report = $this->store()->create($account, $name === '' ? $this->name : $name, $this->templateKey, $this->params(), $this->pages);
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
        if ($this->reportId === null || ! $this->own) {
            return;
        }
        $report = $this->shared ? $this->store()->unshare($this->account(), $this->reportId) : $this->store()->share($this->account(), $this->reportId);
        $this->shared = (bool) $report->is_shared;
        $this->error = null;
        $this->message = __($this->shared ? 'reports_page.shared_on' : 'reports_page.shared_off');
    }

    public function deleteReport(): void
    {
        if ($this->reportId === null || ! $this->own) {
            return;
        }
        $this->store()->delete($this->account(), $this->reportId);
        $this->startTemplate('blank');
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
        return $this->hasScope() && app(ReportComputer::class)->scope($this->account(), $this->params(), export: true)['cities'] !== [];
    }

    /** The saved report by its id when nothing changed since it was opened or saved; otherwise the edited one by a single-use token. */
    public function download(string $format): void
    {
        if (! in_array($format, ReportOutput::FORMATS, true)) {
            return;
        }
        $account = $this->account();
        if (! $this->canExport()) {
            $this->error = __('reports_page.no_export');

            return;
        }
        $locale = app()->getLocale();
        if ($this->reportId !== null && ! $this->dirty) {
            $url = route('reports.saved.document', ['locale' => $locale, 'report' => $this->reportId, 'format' => $format]);
        } else {
            try {
                $token = app(ReportOutput::class)->issueToken($account, $format, $this->params(), $this->pages, $this->name);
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

    /** A short name of an item for the item list. */
    public function itemLabel(array $item): string
    {
        $source = isset($item['data']['source']) ? DatasetRegistry::find((string) $item['data']['source']) : null;
        $kind = $item['type'] === 'chart' ? __('reports_page.chart_'.($item['chart'] ?? 'bar')) : __('reports_page.item_'.$item['type']);
        $detail = $item['title'] ?? ($item['type'] === 'cards' && isset($item['cards']) ? implode(' · ', array_column($item['cards'], 'label')) : null);
        if ($detail === null && $source !== null) {
            $rows = $item['data']['rows']['field'] ?? null;
            $detail = $source->label().($rows !== null && $source->field($rows) ? ' · '.$source->field($rows)->label() : '');
        }

        return $kind.($detail !== null && $detail !== '' ? ' — '.mb_strimwidth((string) $detail, 0, 90, '…') : '');
    }

    public function pageLabel(array $page): string
    {
        return match ($page['type'] ?? null) {
            'cover' => __('reports_page.page_cover').' — '.($page['title'] ?? ''),
            'contents' => (string) ($page['title'] ?? __('reports_page.contents')),
            default => (string) ($page['title'] ?? ''),
        };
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
                'conditionFields' => $editor->conditionFields($dataset),
                'relations' => $editor->relations($account, $dataset),
                'values' => $values,
            ];
        }
        $main = $bySource[(string) ($this->draft['source'] ?? '')] ?? null;

        return [
            // A search type a main source covers stays choosable only where a saved report already uses it (DatasetRegistry::UNLISTED).
            'sources' => array_map(fn ($d) => $d->label(), array_filter($sources,
                fn ($key) => \App\Support\Datasets\DatasetRegistry::listed($key) || in_array($key, array_map('strval', $used), true), ARRAY_FILTER_USE_KEY)),
            'bySource' => $bySource,
            'fields' => $main['fields'] ?? [],
            'types' => $main['types'] ?? [],
            'measureFields' => $main['measureFields'] ?? [],
        ];
    }

    public function render(): View
    {
        $account = $this->account();
        $locale = app()->getLocale();
        $output = app(ReportOutput::class);
        $previewHtml = null;
        $previewError = null;
        try {
            $previewHtml = $this->hasScope() ? $output->previewHtml($account, $this->params(), $this->pages, $locale, $this->name) : null;
        } catch (ValidationException $e) {
            $previewError = collect($e->errors())->flatten()->first();
        }
        $previewError ??= $this->hasScope() ? null : __('reports_page.out_of_scope');
        $answerHtml = null;
        if ($this->answer !== null) {
            try {
                $answerHtml = $output->previewHtml($account, $this->params(),
                    [['type' => 'page', 'title' => (string) ($this->answer['item']['title'] ?? __('reports_page.answer')), 'items' => [$this->answer['item']]]], $locale, $this->name);
            } catch (ValidationException) {
                $this->answer = null;
            }
        }
        $allowedCities = $this->store()->cities($account);
        $en = $locale === 'en';

        return view('livewire.reports-page', [
            'list' => $this->store()->list($account),
            'templates' => ReportTemplates::list($locale),
            'cityOptions' => DB::table('cities')->whereIn('id', $allowedCities ?: [0])->orderBy('id')->get(['id', 'name_ar', 'name_en'])
                ->mapWithKeys(fn ($c) => [(int) $c->id => $en && (string) $c->name_en !== '' ? $c->name_en : $c->name_ar])->all(),
            'previewHtml' => $previewHtml,
            'previewError' => $previewError,
            'answerHtml' => $answerHtml,
            'editable' => $this->editable(),
            'canExport' => $this->canExport(),
            'currentPage' => $this->pages[$this->current] ?? null,
            'editOptions' => $this->editOptions(),
        ]);
    }
}
