<?php

namespace App\Livewire;

use App\Models\WebAccount;
use App\Services\Reports\Builder\ReportComputer;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\Saved\ReportBasket;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Support\Datasets\DatasetRegistry;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * X16 "my report" (/reports/mine): the account's report basket (ReportBasket) on one simple screen. 2. Arrange: the results in order
 * (drag or up / down), each as a table, a chart or numbers, with an optional one-line comment, or removed. 3. Download: a title, then
 * PDF (the print view), Word or PowerPoint of the saved report (ReportOutput through reports.saved.document: export capability per
 * city, audited). Every change is saved at once through ReportStore (its checks, lock_version); nothing computed is stored.
 */
class MyReport extends Component
{
    #[Locked]
    public ?int $reportId = null;

    #[Locked]
    public int $lockVersion = 0;

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $pages = [];

    #[Locked]
    public array $params = [];

    public string $title = '';

    public ?string $error = null;

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }

    public function mount(): void
    {
        abort_unless(app(ReportStore::class)->allowed($this->account()), 403);
        $this->load();
    }

    private function load(): void
    {
        $basket = app(ReportBasket::class)->current($this->account());
        $this->reportId = $basket?->id;
        $this->lockVersion = (int) ($basket?->lock_version ?? 0);
        $this->pages = array_values((array) ($basket?->pages ?? []));
        $this->params = (array) ($basket?->params ?? []);
        $this->title = (string) ($basket?->name ?? '');
    }

    /** Saves the pages (and the title) over the version shown; a save made meanwhile elsewhere reloads the basket with a word. */
    private function save(array $pages, ?string $name = null): bool
    {
        if ($this->reportId === null) {
            return false;
        }
        $name ??= $this->title;
        if (($pages[0]['type'] ?? null) === 'cover') {
            $pages[0] = ReportBasket::cover($name); // the title and today's date; the cities and years are added when computed
        }
        try {
            $report = app(ReportStore::class)->update($this->account(), $this->reportId, $this->lockVersion, ['name' => $name, 'pages' => $pages]);
        } catch (ValidationException $e) {
            $stale = array_key_exists('lock_version', $e->errors());
            $this->load();
            $this->error = $stale ? __('basket.changed_elsewhere') : (collect($e->errors())->flatten()->first() ?? __('reports_page.not_saved'));

            return false;
        }
        $this->lockVersion = (int) $report->lock_version;
        $this->pages = array_values((array) $report->pages);
        $this->title = (string) $report->name;
        $this->error = null;

        return true;
    }

    private function result(int $page): ?array
    {
        $p = $this->pages[$page] ?? null;

        return is_array($p) && ReportBasket::results([$p]) !== [] ? $p : null;
    }

    public function updatedTitle(): void
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $this->title));
        if ($title === '') {
            $this->load();

            return;
        }
        $this->save($this->pages, mb_substr($title, 0, ReportStore::MAX_NAME));
    }

    /** One step up (-1) or down (+1) among the results. */
    public function move(int $page, int $delta): void
    {
        $order = array_keys(ReportBasket::results($this->pages));
        $at = array_search($page, $order, true);
        $to = $at === false ? null : $at + ($delta < 0 ? -1 : 1);
        if ($to === null || ! isset($order[$to])) {
            return;
        }
        [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
        $this->reorder($order);
    }

    /** The results in a new order (their page numbers, as dragged); anything else in the report keeps its place. */
    public function reorder(array $order): void
    {
        $current = array_keys(ReportBasket::results($this->pages));
        $order = array_map('intval', array_values($order));
        $sorted = $order;
        sort($sorted);
        if ($sorted !== $current) {
            return;
        }
        $pages = $this->pages;
        foreach ($current as $i => $slot) {
            $pages[$slot] = $this->pages[$order[$i]];
        }
        $this->save($pages);
    }

    public function remove(int $page): void
    {
        if ($this->result($page) === null) {
            return;
        }
        $pages = $this->pages;
        array_splice($pages, $page, 1);
        $this->save($pages);
    }

    /** Table, one of the charts or numbers (one card per row), checked like any edit of the item. */
    public function setKind(int $page, string $kind): void
    {
        $p = $this->result($page);
        if ($p === null || ! in_array($kind, ReportBasket::KINDS, true)) {
            return;
        }
        $i = ReportBasket::main($p);
        $item = $p['items'][$i];
        try {
            if ($kind === 'number') {
                if (($item['data']['subrows'] ?? []) !== []) {
                    throw ValidationException::withMessages(['draft' => __('basket.number_one_row')]);
                }
                $new = ['type' => 'cards', 'data' => $item['data']];
            } else {
                $editor = app(ReportItemEditor::class);
                $from = $item['type'] === 'cards' ? ['type' => 'table', 'data' => $item['data']] : $item;
                $draft = $editor->draft($from);
                $draft['kind'] = $kind;
                $new = $editor->item($this->account(), $draft);
            }
        } catch (ValidationException $e) {
            $this->error = collect($e->errors())->flatten()->first();

            return;
        }
        $pages = $this->pages;
        $pages[$page]['items'][$i] = $new;
        $this->save($pages);
    }

    /** The one-line comment under a result (a note); empty removes it. */
    public function setComment(int $page, string $text): void
    {
        $p = $this->result($page);
        if ($p === null) {
            return;
        }
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', str_replace(['{{', '}}'], '', $text)));
        $text = mb_substr($text, 0, ReportBasket::MAX_COMMENT);
        $items = $p['items'];
        $at = ReportBasket::commentIndex($p);
        if ($text === '') {
            if ($at === null) {
                return;
            }
            array_splice($items, $at, 1);
        } elseif ($at !== null) {
            $items[$at]['text'] = $text;
        } elseif (count($items) < ReportDefinition::MAX_ITEMS) {
            array_splice($items, ReportBasket::main($p) + 1, 0, [['type' => 'note', 'text' => $text]]);
        }
        $pages = $this->pages;
        $pages[$page]['items'] = array_values($items);
        $this->save($pages);
    }

    /** A new empty report; the one shown stays among the person's reports (the full editor's list). */
    public function startNew(): void
    {
        try {
            app(ReportBasket::class)->start($this->account());
        } catch (ValidationException $e) {
            $this->error = collect($e->errors())->flatten()->first();

            return;
        }
        $this->load();
        $this->error = null;
    }

    public function render(): View
    {
        $results = [];
        foreach (ReportBasket::results($this->pages) as $index => $page) {
            $item = $page['items'][ReportBasket::main($page)];
            $at = ReportBasket::commentIndex($page);
            $results[] = [
                'page' => $index,
                'title' => (string) $page['title'],
                'source' => DatasetRegistry::find((string) $item['data']['source'])?->label() ?? '',
                'kind' => ReportBasket::kindOf($item),
                'comment' => $at === null ? '' : (string) $page['items'][$at]['text'],
            ];
        }
        $export = $this->reportId !== null && $results !== []
            && app(ReportComputer::class)->scope($this->account(), $this->params, export: true)['cities'] !== [];

        return view('livewire.my-report', ['results' => $results, 'export' => $export]);
    }
}
