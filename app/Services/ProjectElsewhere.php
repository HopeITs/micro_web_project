<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Project;
use App\Models\WebAccount;
use App\Services\Agenda\Agenda;
use App\Services\Applications\ApplicationService;
use App\Services\Attachments\AttachmentService;
use App\Services\Complaints\Complaints;
use App\Services\Queues\LegalQueue;
use App\Services\Queues\LogisticsQueue;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\PurchasesListDataset;
use App\Support\Datasets\RestoredItemsDataset;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * X17.3.6 «في الشاشات الأخرى» on the project file: how many rows of this project each other list holds, each a link that opens the list on this
 * project alone. Only the lists the account may open in the project's city, and only counts above zero. Every count is the count of the list it
 * opens (its own source, cities and rules), and all of them are read in one query. Instalments follow the source's own rule: finance.manage in
 * the city (MoneyAccess), so nobody else learns that there are any.
 */
final class ProjectElsewhere
{
    /** Lists on a registered source: key => [source, route, section of the data page]. */
    private const SOURCES = [
        'loans' => ['search_loans', 'finance.loans', null],
        'installments' => ['installments', 'finance.payments', null],
        'purchases' => ['purchases_list', 'finance.purchases', null],
        'checklists' => ['search_checklists', 'checklists.index', null],
        'special_cases' => ['search_special_cases', 'special-cases.index', null],
        'kobo' => ['search_kobo', 'explore.index', 'visits'],
        'me_visits' => ['search_me_visits', 'explore.index', 'visits'],
    ];

    /** In the order they are shown: money, visits, papers, then the work of the team. */
    private const ORDER = ['loans' => 'wallet', 'installments' => 'calendar', 'purchases' => 'cart', 'me_visits' => 'map', 'kobo' => 'clipboard', 'checklists' => 'task', 'strength' => 'chart',
        'special_cases' => 'flag', 'attachments' => 'file', 'executive' => 'clipboard', 'restored' => 'return', 'agenda' => 'calendar', 'legal' => 'scales', 'logistics' => 'truck', 'complaints' => 'flag'];

    public function __construct(private AccountAccess $access) {}

    /** @return list<array{key: string, icon: string, count: int, label: string, url: string}> */
    public function for(WebAccount $account, Project $project): array
    {
        $id = (int) $project->id;
        $city = (int) $project->city_id;
        $lists = $this->sources($account, $project) + $this->own($account, $id, $city);
        if ($lists === []) {
            return [];
        }
        $counts = DB::query();
        foreach ($lists as $key => [$query]) {
            $counts->selectSub($query, $key);
        }
        $counts = (array) $counts->first();
        $out = [];
        foreach (self::ORDER as $key => $icon) {
            $count = (int) ($counts[$key] ?? 0);
            if ($count > 0) {
                [, $route, $query] = $lists[$key];
                $out[] = ['key' => $key, 'icon' => $icon, 'count' => $count, 'label' => trans_choice('project_file.elsewhere.'.$key, $count, ['count' => number_format($count)]),
                    'url' => route($route, ['locale' => app()->getLocale(), ...$query])];
            }
        }

        return $out;
    }

    private function holds(WebAccount $account, int $city, array $capabilities): bool
    {
        foreach ($capabilities as $capability) {
            if (! $this->access->check($account, $city, $capability)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, array{0: Builder, 1: string, 2: array<string, mixed>}> key => count query, route, address */
    private function sources(WebAccount $account, Project $project): array
    {
        $city = (int) $project->city_id;
        $number = ['op' => 'between', 'values' => [(string) $project->project_number, (string) $project->project_number]];
        $out = [];
        foreach (self::SOURCES as $key => [$source, $route, $section]) {
            $dataset = $source === 'purchases_list' ? new PurchasesListDataset : DatasetRegistry::find($source);
            if ($dataset === null || ! $this->holds($account, $city, $dataset->viewCapabilities())) {
                continue;
            }
            // The project's number within its city is this project alone.
            $address = $section === null ? ['cities' => [$city], 'f' => ['number' => $number]]
                : ['s' => $section, 'ds' => $source, 'f' => ['number' => $number, 'city' => ['op' => 'in', 'values' => [(string) $city]]]];
            $out[$key] = [$this->countOf($dataset, (int) $project->id, $city), $route, $key === 'installments' ? ['view' => 'all', ...$address] : $address];
        }

        return $out;
    }

    private function countOf(Dataset $dataset, int $id, int $city): Builder
    {
        return $dataset->lean($this->count($dataset->query()->where($dataset->cityColumn(), $city)->where($dataset->projectColumn(), $id)->toBase()));
    }

    private function count(Builder $query): Builder
    {
        return $query->reorder()->select(DB::raw('COUNT(*)'));
    }

    /** The lists with their own query: each reads `?file=` (OnOneFile), except the restored items, which had `?project=` already. */
    private function own(WebAccount $account, int $id, int $city): array
    {
        $rows = fn (string $table) => DB::table($table.' as x')->where('x.project_id', $id)->whereNull('x.deleted_at');
        $file = ['file' => $id];
        $open = [...$file, 'tab' => 'all'];
        $out = ['strength' => [$rows('project_strength_assessments')->where('x.city_id', $city), 'strength.index', $file]];
        if ($this->holds($account, $city, ['attachments.download'])) {
            $out['attachments'] = [app(AttachmentService::class)->searchQuery($account, ['project' => $id], false), 'attachments.index', $file];
        }
        if ($this->holds($account, $city, ['applications.view', 'executive_files.view'])) {
            $out['executive'] = [$rows('executive_files')->where('x.city_id', $city), 'executive.index', $file];
        }
        if ($this->holds($account, $city, ['restored.view'])) {
            $out['restored'] = [RestoredItemsDataset::ofProject((new RestoredItemsDataset)->query(), $id)->toBase(), 'restored.index', ['project' => $id]];
        }
        // The lists below read the row's own city, which may not be the project's.
        $in = fn (Builder $query, object $service) => $query->whereIn('x.city_id', $service->cities($account)->pluck('id')->all());
        foreach (['agenda' => ['activities', Agenda::class, 'agenda.index', [...$file, 'tab' => 'team', 'look' => 'list']], 'complaints' => ['complaints', Complaints::class, 'complaints.index', $open],
            'legal' => ['legal_queue_items', LegalQueue::class, 'legal-queue.index', $open], 'logistics' => ['logistics_queue_items', LogisticsQueue::class, 'logistics-queue.index', $open]] as $key => [$table, $service, $route, $address]) {
            $service = app($service);
            if ($service->cities($account)->contains('id', $city)) {
                $out[$key] = [$in($rows($table), $service), $route, $address];
                if (in_array($key, ['legal', 'logistics'], true)) {
                    // Both queues show a row once per beneficiary of its project.
                    $out[$key][0]->leftJoin('project_applicants as pa', fn ($j) => $j->on('pa.project_id', '=', 'x.project_id')->where('pa.role', ApplicationService::BENEFICIARY)->whereNull('pa.deleted_at'));
                }
            }
        }

        return array_map(fn (array $list) => [$this->count($list[0]), $list[1], $list[2]], $out);
    }
}
