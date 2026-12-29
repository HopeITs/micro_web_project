<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\AccountAccess;
use App\Services\ProjectNumberAllocator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * X17.3.6: a list with its own query (HasPlainListBar) opened on the rows of one project file, `?file=<project id>`: the links «في الشاشات
 * الأخرى» of the project file (App\Services\ProjectElsewhere). The condition is said in the title and in a chip that removes it; the list
 * filters by the project itself, inside the cities the account may read there.
 */
trait OnOneFile
{
    #[Url(except: null)]
    public ?int $file = null;

    private ?string $fileName = null;

    /** @return list<array{key: string, label: string, summary: string}> */
    protected function fileChips(): array
    {
        if ($this->file === null) {
            return [];
        }
        if ($this->fileName === null) {
            $cities = app(AccountAccess::class)->cities(auth()->user(), 'projects.view')->pluck('id')->all();
            $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $this->file)->whereNull('p.deleted_at')->whereIn('p.city_id', $cities)->first(['c.code', 'p.project_number']);
            $this->fileName = $project === null ? '—' : ProjectNumberAllocator::display((string) $project->code, (int) $project->project_number);
        }

        return [['key' => 'file', 'label' => __('hc.one_file'), 'summary' => $this->fileName]];
    }
}
