<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Reports\TableExport;
use App\Services\Staff\AuditLogService;
use App\Support\TableTools\ExportSnapshot;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** M4.19 audit log: the website trail and the desktop history of the administrator's cities, on screen and as Excel/CSV. Read only. */
final class AuditLogController
{
    private const DATE = ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'];

    private const SORT = ['sort' => ['nullable', 'string', 'max:20'], 'dir' => ['nullable', 'in:asc,desc']];

    /** X7 T10d: an old address names one city / kind / area / table (`?kind=change`), the list names several: both become a list. */
    private function listify(Request $request, array $keys): void
    {
        foreach ($keys as $key) {
            $value = $request->query($key);
            if ($value !== null && ! is_array($value)) {
                $request->merge([$key => $value === '' ? [] : [$value]]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function webFilters(Request $request): array
    {
        $this->listify($request, ['city', 'kind', 'area']);

        return $request->validate([
            'city' => ['nullable', 'array', 'max:50'], 'city.*' => ['integer', 'min:1'], 'from' => self::DATE, 'to' => self::DATE,
            'kind' => ['nullable', 'array', 'max:4'], 'kind.*' => ['in:change,view,security,denied'],
            'area' => ['nullable', 'array', 'max:20'], 'area.*' => ['in:'.implode(',', array_keys(AuditLogService::AREAS))],
            'actor' => ['nullable', 'string', 'max:100'], 'format' => ['nullable', 'in:xlsx,csv'],
        ] + self::SORT);
    }

    /** @return array<string, mixed> */
    private function desktopFilters(Request $request): array
    {
        $this->listify($request, ['city', 'table']);

        return $request->validate([
            'city' => ['nullable', 'array', 'max:50'], 'city.*' => ['integer', 'min:1'], 'from' => self::DATE, 'to' => self::DATE,
            'table' => ['nullable', 'array', 'max:60'], 'table.*' => ['string', 'max:100'], 'user' => ['nullable', 'string', 'max:100'], 'q' => ['nullable', 'string', 'max:100'],
            'format' => ['nullable', 'in:xlsx,csv'],
        ] + self::SORT);
    }

    /** The page hosts the live list (App\Livewire\AdminAuditList), which reads the address and checks the capability on every round trip. */
    public function index(Request $request, string $locale, AuditLogService $log): View
    {
        $log->cities($request->user())->isEmpty() && $this->refuse($request, $log);

        return view('admin.audit');
    }

    private function refuse(Request $request, AuditLogService $log): never
    {
        $log->web($request->user(), []); // refuses and records the denial

        abort(403);
    }

    public function export(Request $request, string $locale, AuditLogService $log, TableExport $export): StreamedResponse
    {
        $filters = ExportSnapshot::pull($request, 'audit-web') ?? $this->webFilters($request);
        $rows = $log->webExport($request->user(), $filters);

        return $export->stream(TableExport::format($filters['format'] ?? (is_string($request->query('format')) ? $request->query('format') : null)), 'audit-log-web-'.now()->format('Ymd-His'), AuditLogService::webHeadings(), $rows, [0], app()->isLocale('ar'));
    }

    public function desktop(Request $request, string $locale, AuditLogService $log): View
    {
        $log->cities($request->user())->isEmpty() && $this->refuse($request, $log);

        return view('admin.audit-desktop');
    }

    public function desktopExport(Request $request, string $locale, AuditLogService $log, TableExport $export): StreamedResponse
    {
        $filters = ExportSnapshot::pull($request, 'audit-desktop') ?? $this->desktopFilters($request);
        $rows = $log->desktopExport($request->user(), $filters);

        return $export->stream(TableExport::format($filters['format'] ?? (is_string($request->query('format')) ? $request->query('format') : null)), 'audit-log-desktop-'.now()->format('Ymd-His'), AuditLogService::desktopHeadings(), $rows, [0], app()->isLocale('ar'));
    }
}
