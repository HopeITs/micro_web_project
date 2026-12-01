<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Reports\Builder\ReportComputer;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\Builder\ReportQuestion;
use App\Services\Reports\Builder\ReportTemplates;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Support\Datasets\DatasetRegistry;
use Illuminate\Contracts\View\View;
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
        if (! $this->editable() || ! isset($this->pages[$index]) || count($this->pages) <= 1) {
            return;
        }
        array_splice($this->pages, $index, 1);
        $this->current = max(0, min($this->current, count($this->pages) - 1));
        $this->changed();
    }

    public function movePage(int $index, int $delta): void
    {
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
        $p = $this->contentPage();
        if (! $this->editable() || $p === null || ! isset($this->pages[$p]['items'][$index])) {
            return;
        }
        array_splice($this->pages[$p]['items'], $index, 1);
        $this->changed();
    }

    public function moveItem(int $index, int $delta): void
    {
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
        ]);
    }
}
