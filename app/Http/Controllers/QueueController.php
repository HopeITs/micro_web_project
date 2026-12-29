<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use App\Services\Queues\LegalQueue;
use App\Services\Queues\LogisticsQueue;
use App\Services\Reports\TableExport;
use App\Support\RowOrder;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X13.4 the lawyer's queue and the logistics queue: the pages are Livewire (`LegalQueuePage`, `LogisticsQueuePage`); printing from a row and the Excel files are here. */
final class QueueController
{
    public function legal(Request $request, LegalQueue $queue): View
    {
        abort_if($queue->cities($request->user())->isEmpty(), 403);

        return view('queues.legal');
    }

    public function logistics(Request $request, LogisticsQueue $queue): View
    {
        abort_if($queue->cities($request->user())->isEmpty(), 403);

        return view('queues.logistics');
    }

    /** Records the printing on the row, then opens the existing paper (which checks its own rights again). */
    public function printLegal(Request $request, string $locale, int $item, string $paper, LegalQueue $queue): RedirectResponse
    {
        return redirect()->to($queue->print($request->user(), $item, $paper));
    }

    /** The rows of either queue as filtered; only cities where the account holds `reports.export`. */
    public function export(Request $request, string $locale, LegalQueue $legal, LogisticsQueue $logistics, AccountAccess $access, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $filters = ExportSnapshot::pull($request, 'queues');
        abort_if($filters === null, 404);
        $which = $filters['queue'] ?? 'legal';
        $cities = ($which === 'legal' ? $legal->cities($account) : $logistics->cities($account))
            ->filter(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'))->pluck('id')->map(fn ($i) => (int) $i)->all();
        abort_if($cities === [], 403);
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $cities));
        $chosen = $chosen === [] ? $cities : $chosen;

        if ($which === 'legal') {
            $rows = RowOrder::apply($legal->rows($account, $chosen, $filters), (string) ($filters['sort'] ?? ''), LegalQueue::ORDERS);
            $headings = array_map(fn ($k) => __('queues.'.$k), ['project', 'beneficiary', 'career', 'city', 'kind', 'date', 'time', 'state', 'printed', 'done', 'note']);
            $lines = array_map(fn ($r) => [$r['project'], $r['beneficiary'], $r['career'], $r['city'], __('queues.legal.kinds.'.$r['kind']), $r['scheduled_on'], $r['time'],
                __('queues.legal.status.'.$r['status']), trim(($r['printed_at'] ?? '').' '.($r['printed_by'] ?? '')), trim(($r['done_on'] ?? '').' '.($r['done_by'] ?? '')), $r['note']], $rows);
        } else {
            $rows = RowOrder::apply($logistics->rows($account, $chosen, $filters), (string) ($filters['sort'] ?? ''), LogisticsQueue::ORDERS);
            $headings = array_map(fn ($k) => __('queues.'.$k), ['project', 'beneficiary', 'career', 'city', 'state', 'logistics.tick1', 'logistics.tick2', 'logistics.final_amount', 'logistics.hold_amount', 'logistics.currency']);
            $headings[] = __('funding.tranche');
            $lines = array_map(fn ($r) => [$r['project'], $r['beneficiary'], $r['career'], $r['city'], __('queues.logistics.status.'.$r['status']),
                trim(($r['logistics_on'] ?? '').' '.($r['logistics_by'] ?? '')), trim(($r['team_on'] ?? '').' '.($r['team_by'] ?? '')), $r['final_amount'], $r['hold_amount'], $r['currency'], $r['tranche']], $rows);
        }

        return $export->stream(TableExport::format($request->query('format')), $which.'-queue-'.now()->format('Y-m-d'), $headings, $lines, [], app()->isLocale('ar'));
    }
}
