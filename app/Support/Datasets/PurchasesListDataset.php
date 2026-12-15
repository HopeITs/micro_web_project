<?php

namespace App\Support\Datasets;

use App\Models\Purchase;
use App\Services\ProjectNumberAllocator;
use Illuminate\Database\Eloquent\Builder;

/**
 * X7 T12a: the purchased items of every project (table `purchases`), one row per item, for the Purchasing list page of the Finance section.
 * Not offered in the workspace or the report builder (it is not in DatasetRegistry); only the list page reads it. Reading needs applications.view
 * and purchasing.view in the city, as the project's purchasing page; the export needs reports.export. No national number or mobile column.
 * Same project joins as the other search types (only projects with a state in force).
 */
final class PurchasesListDataset extends SearchTypeDataset
{
    public function mode(): string
    {
        return 'purchases';
    }

    public function key(): string
    {
        return 'purchases_list';
    }

    public function label(): string
    {
        return __('purchases_list.title');
    }

    public function group(): string
    {
        return 'money';
    }

    public function viewCapabilities(): array
    {
        return ['applications.view', 'purchasing.view'];
    }

    public function exportCapabilities(): array
    {
        return [$this->exportCapability()];
    }

    public function listRoute(): ?string
    {
        return 'finance.purchases';
    }

    public function query(): Builder
    {
        // Purchase::query() carries CityScope and soft deletes.
        return $this->withProject(Purchase::query(), 'purchases.project_id');
    }

    protected function define(): array
    {
        $number = new Field('number', 'search.columns.number', 'number', 'pr.project_number', with: ['row_city_code' => 'ci.code', 'row_project_id' => 'pr.id'],
            cell: fn (object $row) => [
                'text' => ProjectNumberAllocator::display((string) $row->row_city_code, (int) $row->col_number),
                'href' => route('purchasing.show', ['locale' => app()->getLocale(), 'project' => $row->row_project_id]), 'ltr' => false, 'class' => 'hc-pnum',
            ]);
        $others = $this->projectFields('project', ['beneficiary', 'state', 'donor', 'city']);

        return [
            $number,
            $others[0], // beneficiary
            new Field('item', 'purchases_list.columns.item', 'text', 'purchases.item_name'),
            new Field('historical', 'restored_editor.historical', 'bool', 'purchases.is_historical'),
            new Field('brand', 'purchases_list.columns.brand', 'text', 'purchases.brand'),
            $this->lookupField('category', 'purchases.purchasing_category_id', 'purchasing_categories', 'purchases_list.columns.category'),
            new Field('quantity', 'purchases_list.columns.quantity', 'number', 'purchases.quantity'),
            new Field('price', 'purchases_list.columns.price', 'money', 'purchases.price'),
            new Field('currency', 'purchases_list.columns.currency', 'enum', 'purchases.currency', groupable: true, options: fn () => ['SYP' => 'SYP', 'USD' => 'USD']),
            new Field('total', 'purchases_list.columns.total', 'money', 'COALESCE(purchases.quantity, 0) * COALESCE(purchases.price, 0)'),
            new Field('invoice_date', 'purchases_list.columns.invoice_date', 'date', 'purchases.invoice_date'),
            new Field('invoice_number', 'purchases_list.columns.invoice_number', 'text', 'purchases.invoice_number'),
            new Field('trader', 'purchases_list.columns.trader', 'text', 'purchases.trader_name'),
            $others[1], // state
            $others[2], // donor
            $others[3], // city
        ];
    }

    public function defaultColumns(): array
    {
        return ['number', 'beneficiary', 'item', 'category', 'quantity', 'price', 'currency', 'total', 'invoice_date', 'city'];
    }

    protected function rowSelect(): array
    {
        return ['purchases.id as id'];
    }

    protected function defaultOrder(Builder $query): void
    {
        parent::defaultOrder($query);
        $query->orderBy('purchases.id');
    }
}
