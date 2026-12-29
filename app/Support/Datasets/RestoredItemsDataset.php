<?php

namespace App\Support\Datasets;

use App\Models\RestoredItem;
use App\Models\WebAccount;
use App\Services\ProjectNumberAllocator;
use App\Services\RestoredItems\RestoredItemsService;
use App\Support\ArabicSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** X14: a recovery lot may have quantities in several disposition states at once. */
final class RestoredItemsDataset extends SearchTypeDataset
{
    public const STATES = ['stock', 'sale', 'free', 'destroy'];

    public function mode(): string
    {
        return 'restored';
    }

    public function key(): string
    {
        return 'restored_items';
    }

    public function label(): string
    {
        return __('restored.title');
    }

    public function group(): string
    {
        return 'money';
    }

    public function viewCapabilities(): array
    {
        return ['projects.view', 'restored.view'];
    }

    public function exportCapabilities(): array
    {
        return ['reports.export'];
    }

    public function listRoute(): ?string
    {
        return 'restored.index';
    }

    public function cityColumn(): string
    {
        return 'restored_items.city_id';
    }

    /** Kept public so list and export use the same guarded destination projection. */
    public function permittedCityIds(): array
    {
        $account = auth()->user();

        return $account instanceof WebAccount
            ? app(RestoredItemsService::class)->cities($account)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    /** Both on their ids. */
    protected function optionalJoins(): array
    {
        return [...parent::optionalJoins(), 'origin_project', 'origin_city'];
    }

    public function query(): Builder
    {
        $ids = $this->permittedCityIds();

        return $this->withProject(RestoredItem::query(), 'restored_items.source_project_id')
            ->join('purchases as pu', 'pu.id', '=', 'restored_items.purchase_id')
            ->leftJoin('projects as origin_project', 'origin_project.id', '=', 'pu.project_id')
            ->leftJoin('cities as origin_city', 'origin_city.id', '=', 'origin_project.city_id')
            ->whereIn('restored_items.city_id', $ids === [] ? [0] : $ids)
            ->whereIn('pr.city_id', $ids === [] ? [0] : $ids);
    }

    /** The items recovered from a project or delivered to it. */
    public static function ofProject(Builder $query, int $project): Builder
    {
        return $query->where(function (Builder $q) use ($project) {
            $q->where('restored_items.source_project_id', $project)
                ->orWhereExists(fn ($target) => $target->selectRaw('1')->from('restored_dispositions as project_disposition')
                    ->whereColumn('project_disposition.restored_item_id', 'restored_items.id')->where('project_disposition.target_project_id', $project)->whereNull('project_disposition.deleted_at'));
        });
    }

    public static function quantitySql(string $state): string
    {
        $sum = fn (?string $kind) => '(SELECT COALESCE(SUM(rd.quantity), 0) FROM restored_dispositions rd WHERE rd.restored_item_id = restored_items.id AND rd.deleted_at IS NULL'
            .($kind === null ? '' : " AND rd.kind = '{$kind}'").')';

        return match ($state) {
            'stock' => '(restored_items.quantity - '.$sum(null).')',
            'sale', 'free', 'destroy' => $sum($state),
            default => '0',
        };
    }

    private function originalSql(string $column): string
    {
        $ids = implode(',', $this->permittedCityIds() ?: [0]);

        return "CASE WHEN origin_project.deleted_at IS NULL AND origin_project.city_id IN ({$ids}) THEN {$column} ELSE NULL END";
    }

    /** Only projects in readable cities may leave the server in a destination column. */
    private function targetNumbersSql(): string
    {
        $ids = implode(',', $this->permittedCityIds() ?: [0]);
        $number = DB::getDriverName() === 'sqlite' ? "tc.code || '-' || tp.project_number" : "CONCAT(tc.code, '-', tp.project_number)";

        return "(SELECT GROUP_CONCAT(DISTINCT {$number}) FROM restored_dispositions td JOIN projects tp ON tp.id = td.target_project_id JOIN cities tc ON tc.id = tp.city_id"
            ." WHERE td.restored_item_id = restored_items.id AND td.deleted_at IS NULL AND tp.deleted_at IS NULL AND tp.city_id IN ({$ids}))";
    }

    protected function define(): array
    {
        $projects = $this->projectFields('project', ['beneficiary', 'project_type', 'city']);
        $label = fn (string $key) => 'restored.columns.'.$key;

        return [
            new Field('item', $label('item'), 'text', 'pu.item_name', with: ['row_item_id' => 'restored_items.id'],
                cell: fn (object $row) => ['text' => (string) $row->col_item, 'href' => route('restored.show', ['locale' => app()->getLocale(), 'item' => $row->row_item_id])]),
            new Field('number', $label('number'), 'number', 'pr.project_number', with: ['row_city_code' => 'ci.code', 'row_project_id' => 'pr.id'],
                cell: fn (object $row) => ['text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_number),
                    'href' => route('projects.show', ['locale' => app()->getLocale(), 'project' => $row->row_project_id]), 'ltr' => false, 'class' => 'hc-pnum']),
            $projects[0],
            new Field('origin_number', $label('origin_number'), 'number', $this->originalSql('origin_project.project_number'),
                with: ['row_origin_code' => $this->originalSql('origin_city.code')],
                cell: fn (object $row) => ['text' => $row->col_origin_number === null ? '' : ProjectNumberAllocator::display((string) $row->row_origin_code, (int) $row->col_origin_number), 'ltr' => false]),
            $projects[1],
            $this->lookupField('category', 'pu.purchasing_category_id', 'purchasing_categories', $label('category')),
            new Field('description', $label('description'), 'text', 'restored_items.description'),
            new Field('quantity', $label('quantity'), 'number', 'restored_items.quantity', aggregatable: true),
            new Field('available', $label('available'), 'number', self::quantitySql('stock'), aggregatable: true),
            new Field('sold', $label('sold'), 'number', self::quantitySql('sale'), aggregatable: true),
            new Field('free', $label('free'), 'number', self::quantitySql('free'), aggregatable: true),
            new Field('destroyed', $label('destroyed'), 'number', self::quantitySql('destroy'), aggregatable: true),
            new Field('purchase_price', $label('purchase_price'), 'money', $this->originalSql('pu.price')),
            new Field('purchase_currency', $label('purchase_currency'), 'enum', $this->originalSql('pu.currency'), options: fn () => ['SYP' => 'SYP', 'USD' => 'USD']),
            new Field('current_new_price', $label('current_new_price'), 'money', 'restored_items.current_new_price'),
            new Field('current_used_price', $label('current_used_price'), 'money', 'restored_items.current_used_price'),
            new Field('currency', $label('currency'), 'enum', 'restored_items.currency', options: fn () => ['SYP' => 'SYP', 'USD' => 'USD']),
            new Field('priced_on', $label('priced_on'), 'date', 'restored_items.priced_on'),
            new Field('recovered_on', $label('recovered_on'), 'date', 'restored_items.recovered_on'),
            new Field('invoice_number', $label('invoice_number'), 'text', $this->originalSql('pu.invoice_number')),
            new Field('invoice_date', $label('invoice_date'), 'date', $this->originalSql('pu.invoice_date')),
            new Field('target_numbers', $label('target_numbers'), 'text', $this->targetNumbersSql()),
            new Field('needs_pricing', $label('needs_pricing'), 'bool', '(CASE WHEN restored_items.current_used_price IS NULL THEN 1 ELSE 0 END)'),
            new Field('notes', $label('notes'), 'text', 'restored_items.notes'),
            $projects[2],
        ];
    }

    public function defaultColumns(): array
    {
        return ['item', 'number', 'beneficiary', 'category', 'quantity', 'available', 'sold', 'free', 'destroyed', 'current_used_price', 'currency', 'recovered_on', 'city'];
    }

    protected function rowSelect(): array
    {
        return ['restored_items.id as id'];
    }

    protected function defaultOrder(Builder $query): void
    {
        $query->orderByDesc('restored_items.id');
    }

    public function search(Builder $query, string $text): Builder
    {
        $terms = SearchTerms::split($text);
        if ($terms === []) {
            return $query;
        }
        $ids = $this->permittedCityIds();

        return $query->where(function (Builder $any) use ($terms, $ids) {
            foreach ($terms as $term) {
                $number = ProjectNumberAllocator::parse($term);
                if ($number !== null) {
                    [$code, $value] = $number;
                    $any->orWhere(fn (Builder $q) => $q->where('pr.project_number', $value)->when($code !== null, fn ($q) => $q->where('ci.code', $code)));
                    $any->orWhereExists(function ($q) use ($ids, $value, $code) {
                        $q->selectRaw('1')->from('restored_dispositions as ds')->join('projects as dp', 'dp.id', '=', 'ds.target_project_id')
                            ->join('cities as dc', 'dc.id', '=', 'dp.city_id')->whereColumn('ds.restored_item_id', 'restored_items.id')
                            ->whereNull('ds.deleted_at')->whereNull('dp.deleted_at')->whereIn('dp.city_id', $ids ?: [0])
                            ->where('dp.project_number', $value)->when($code !== null, fn ($q) => $q->where('dc.code', $code));
                    });

                    continue;
                }
                $any->orWhere(function (Builder $all) use ($term, $ids) {
                    foreach (SearchTerms::words($term) as $word) {
                        $all->where(function (Builder $wordQuery) use ($word, $ids) {
                            foreach (['pu.item_name', 'restored_items.description', 'bp.first_name', 'bp.father_name', 'bp.last_name'] as $column) {
                                ArabicSearch::orWhereLike($wordQuery, $column, $word);
                            }
                            $wordQuery->orWhereExists(function ($q) use ($word, $ids) {
                                $q->selectRaw('1')->from('restored_dispositions as ds')->join('projects as dp', 'dp.id', '=', 'ds.target_project_id')
                                    ->join('project_applicants as da', 'da.project_id', '=', 'dp.id')->join('people as dperson', 'dperson.id', '=', 'da.person_id')
                                    ->whereColumn('ds.restored_item_id', 'restored_items.id')->whereNull('ds.deleted_at')->whereNull('dp.deleted_at')
                                    ->whereNull('da.deleted_at')->whereNull('dperson.deleted_at')->whereIn('dp.city_id', $ids ?: [0])
                                    ->where(function ($names) use ($word) {
                                        foreach (['dperson.first_name', 'dperson.father_name', 'dperson.last_name'] as $column) {
                                            ArabicSearch::orWhereLike($names, $column, $word);
                                        }
                                    });
                            });
                        });
                    }
                });
            }
        });
    }
}
