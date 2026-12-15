<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use App\Services\Agenda\Agenda;
use App\Services\Reports\TableExport;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** X13.2 the team agenda: the page is the Livewire `AgendaPage`; the Excel file of the month's activities as filtered is here. */
final class AgendaController
{
    public function index(Request $request, Agenda $agenda): View
    {
        abort_if($agenda->cities($request->user())->isEmpty(), 403);

        return view('agenda.index');
    }

    /** Every activity of the month, tab, search, cities and filters; only cities where the account holds `reports.export`. */
    public function export(Request $request, string $locale, Agenda $agenda, AccountAccess $access, TableExport $export): StreamedResponse
    {
        $account = $request->user();
        $filters = ExportSnapshot::pull($request, 'agenda');
        abort_if($filters === null, 404);
        $allowed = $agenda->cities($account)->filter(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        abort_if($allowed === [], 403);
        $chosen = array_values(array_intersect(array_map('intval', $filters['cities'] ?? []), $allowed));
        $filters['cities'] = $chosen === [] ? $allowed : $chosen;
        $month = preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', (string) ($filters['month'] ?? '')) === 1 ? $filters['month'] : now()->format('Y-m');
        $filters['mine'] = ($filters['tab'] ?? '') === 'mine';
        $rows = $agenda->between($account, $month.'-01', Carbon::createFromFormat('Y-m-d', $month.'-01')->endOfMonth()->toDateString(), $filters);

        $headings = array_map(fn ($k) => __('agenda.'.$k), ['date', 'from', 'to', 'kind', 'inside_outside', 'project', 'beneficiary', 'team', 'where', 'status_label', 'result', 'note']);
        $lines = (function () use ($rows) {
            foreach ($rows as $r) {
                yield [$r['on_date'], $r['starts_at'], $r['ends_at'], $r['kind'], __('agenda.places.'.$r['kind_place']), $r['project'], $r['beneficiary'],
                    implode('، ', array_column($r['team'], 'name')), $r['place'], __('agenda.status.'.$r['status']), $r['result'], $r['note']];
            }
        })();

        return $export->stream(TableExport::format($request->query('format')), 'agenda-'.$month, $headings, $lines, [], app()->isLocale('ar'));
    }
}
