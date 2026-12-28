<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use App\Services\FollowUp\FollowBoard;
use App\Services\FollowUp\MySteps;
use App\Services\Reports\TableExport;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X13.1b "project follow-up": the page is the Livewire `FollowBoardPage`; the Excel file of the files shown (every step of every phase) is here. */
final class FollowBoardController
{
    public function index(Request $request, FollowBoard $board): View
    {
        abort_if($board->cities($request->user())->isEmpty(), 403);

        return view('follow.index');
    }

    /** Every file of the current view (my steps, all files, stuck, waiting to be told, one step), search, cities and filters (all pages and phases), one column per step; only cities where the account holds `reports.export`. */
    public function export(Request $request, string $locale, FollowBoard $board, MySteps $my, AccountAccess $access, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $filters = ExportSnapshot::pull($request, 'follow-board');
        abort_if($filters === null, 404);
        $allowed = $board->cities($account)->filter(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        abort_if($allowed === [], 403);
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $allowed));
        $filters['cities'] = $chosen === [] ? $allowed : $chosen;
        $tab = in_array($filters['tab'] ?? '', FollowBoard::TABS, true) ? $filters['tab'] : 'team';
        $rows = $my->view($account, $board->files($account, $filters), $tab, isset($filters['step']) ? (int) $filters['step'] : null);

        $steps = [];
        foreach (FollowBoard::PHASES as $phase) {
            array_push($steps, ...$board->columns($phase));
        }
        $headings = [__('follow.desk.project'), __('follow.board.beneficiary'), __('follow.desk.state'), __('follow.responsible'), __('follow.desk.next'),
            __('follow.board.done_of'), __('follow.board.since'), __('follow.board.days'), ...array_map(fn ($s) => $s->label, $steps)];
        $label = fn (array $step) => match (true) {
            $step['applies'] === 'no' => __('follow.not_applicable'),
            $step['applies'] === 'later' => __('follow.later'),
            default => $step['hint'] ?? __('follow.status.'.$step['status']),
        };
        $lines = (function () use ($rows, $steps, $label) {
            foreach ($rows as $r) {
                $byId = collect($r['steps'])->keyBy('id');
                yield [$r['code'].'-'.$r['number'], $r['name'], $r['state'], $r['responsible'] ?? __('follow.no_responsible'),
                    $r['urgent'] ? __('follow.desk.urgent') : $r['next']['name'].($r['next']['hint'] === null ? '' : ' — '.$r['next']['hint']), $r['done'].' / '.$r['total'], $r['since'], $r['days'],
                    ...array_map(fn ($s) => isset($byId[$s->id]) ? $label($byId[$s->id]) : '', $steps)];
            }
        })();

        return $export->stream(TableExport::format($request->query('format')), 'project-follow-up-'.now()->format('Ymd-His'), $headings, $lines, [7], app()->isLocale('ar'));
    }
}
