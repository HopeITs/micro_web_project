<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Livewire\RestoredItemsList;
use App\Services\Reports\DatasetExport;
use App\Services\RestoredItems\RestoredItemsService;
use App\Services\RestoredItems\RestoredWorkbookPreview;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class RestoredItemsController
{
    public function index(Request $request, RestoredItemsService $service): View
    {
        abort_if($service->cities($request->user())->isEmpty(), 403);

        return view('restored-items.index');
    }

    public function create(Request $request, RestoredItemsService $service): View
    {
        abort_if($service->cities($request->user(), true)->isEmpty(), 403);

        return view('restored-items.editor', ['itemId' => null]);
    }

    public function preview(Request $request, RestoredItemsService $service, RestoredWorkbookPreview $preview): View
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:200'], 'city' => ['nullable', 'integer'], 'page' => ['nullable', 'integer', 'min:1']]);
        $cities = $service->cities($request->user());
        abort_if($cities->isEmpty(), 403);
        $rows = $preview->rows($request->user());
        $search = trim($validated['q'] ?? '');
        $city = (int) ($validated['city'] ?? 0);
        $filtered = $rows->filter(fn ($row) => ($city === 0 || $row['city_id'] === $city)
            && ($search === '' || mb_stripos(implode(' ', [$row['item_name'], $row['description'], $row['category'], $row['city_code'].'-'.$row['project_number']]), $search) !== false))->values();
        $page = (int) ($validated['page'] ?? 1);
        $paginator = new LengthAwarePaginator($filtered->forPage($page, 50)->values(), $filtered->count(), 50, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return view('restored-items.preview', ['rows' => $paginator, 'cities' => $cities, 'search' => $search, 'city' => $city]);
    }

    public function project(Request $request, string $locale, int $project, RestoredItemsService $service): View
    {
        $service->project($request->user(), $project);

        return view('restored-items.project', ['projectId' => $project]);
    }

    public function show(Request $request, string $locale, int $item, RestoredItemsService $service): View
    {
        $service->detail($request->user(), $item);

        return view('restored-items.editor', ['itemId' => $item]);
    }

    public function batch(Request $request, RestoredItemsService $service): View
    {
        $validated = $request->validate(['items' => ['required', 'array', 'min:1', 'max:100'], 'items.*' => ['required', 'integer', 'min:1', 'distinct']]);
        foreach ($validated['items'] as $id) {
            abort_unless($service->detail($request->user(), (int) $id)['canManage'], 403);
        }

        return view('restored-items.editor', ['itemId' => null, 'batchItems' => $validated['items']]);
    }

    public function export(Request $request, string $locale, string $token, DatasetExport $export): StreamedResponse
    {
        return $export->fromToken($request->user(), $token, RestoredItemsList::class);
    }
}
