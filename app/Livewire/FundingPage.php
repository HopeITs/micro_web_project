<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\EasesSearching;
use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\FiltersInColumns;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\OrdersRows;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\AccountAccess;
use App\Services\Queues\FundingTranches;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * X13.5 the funding tranches of the cities: the project manager (`funding.manage`) adds, changes and deletes them and sees each balance.
 * X17.3.2: drawn in the new list look (<x-list.plain>); a tranche is deleted from its own window, after a question.
 */
class FundingPage extends Component
{
    use EasesSearching;
    use ExportsPrivately;
    use FiltersInColumns;
    use HasPlainListBar;
    use OrdersRows;
    use PicksForExcel;

    public string $q = '';

    #[Url(except: 'all')]
    public string $tab = 'all';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    /** @var list<string> */
    public array $donor = [];

    /** @var list<string> */
    public array $currency = [];

    #[Url(except: '')]
    public string $sort = '';

    public string $notice = '';

    /** The tranche being edited; 0 = a new one; null = the form is closed. */
    public ?int $editing = null;

    public ?int $confirmDelete = null;

    /** @var array<string, string> */
    public array $form = [];

    private const TABS = ['all', 'open', 'near', 'expired'];

    private function service(): FundingTranches
    {
        return app(FundingTranches::class);
    }

    public function mount(): void
    {
        in_array($this->tab, self::TABS, true) || $this->tab = 'all';
    }

    public function selectTab(string $key): void
    {
        $this->tab = in_array($key, self::TABS, true) ? $key : 'all';
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
    }

    public function clearFilters(): void
    {
        $this->reset('q', 'cities', 'donor', 'currency', 'askNote');
        $this->tab = 'all';
    }

    private function blank(): array
    {
        $cities = $this->service()->cities(auth()->user());

        return ['city_id' => (string) ($cities->count() === 1 ? $cities->first()->id : ''), 'donor_id' => '', 'donor_group_id' => '', 'tranche_number' => '', 'amount' => '', 'currency' => 'USD', 'valid_from' => '', 'valid_to' => '', 'note' => ''];
    }

    public function add(): void
    {
        $this->resetErrorBag();
        $this->confirmDelete = null;
        $this->form = $this->blank();
        $this->editing = 0;
    }

    public function edit(int $id): void
    {
        $this->resetErrorBag();
        $this->confirmDelete = null;
        $row = collect($this->service()->rows(auth()->user(), [], ['tab' => 'all']))->firstWhere('id', $id) ?? abort(404);
        $this->form = ['city_id' => (string) $row['city_id'], 'donor_id' => (string) $row['donor_id'], 'donor_group_id' => (string) ($row['donor_group_id'] ?? ''), 'tranche_number' => $row['number'],
            'amount' => (string) $row['amount'], 'currency' => $row['currency'], 'valid_from' => (string) $row['from'], 'valid_to' => (string) $row['to'], 'note' => (string) $row['note']];
        $this->editing = $id;
    }

    public function updatedFormDonorId(): void
    {
        $this->form['donor_group_id'] = '';
    }

    public function close(): void
    {
        $this->editing = $this->confirmDelete = null;
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $city = (int) ($this->form['city_id'] ?? 0);
        $this->service()->cities(auth()->user())->contains('id', $city) || throw ValidationException::withMessages(['form.city_id' => __('funding.errors.city')]);
        $this->service()->save(auth()->user(), $this->editing ?: null, $city, $this->form);
        $this->notice = __($this->editing ? 'funding.saved_edit' : 'funding.saved_new', ['tranche' => $this->form['tranche_number']]);
        $this->editing = null;
    }

    public function askDelete(int $id): void
    {
        $this->confirmDelete = $id;
        $this->editing = null;
        $this->resetErrorBag();
    }

    public function delete(): void
    {
        $this->resetErrorBag();
        $this->service()->delete(auth()->user(), (int) $this->confirmDelete);
        $this->notice = __('funding.deleted');
        $this->confirmDelete = null;
    }

    // ---------------------------------------------------------------- list bar and export

    protected function orders(): array
    {
        return FundingTranches::ORDERS;
    }

    private function filters(): array
    {
        return ['tab' => $this->tab, 'q' => $this->q, 'cities' => $this->cities, 'donor' => $this->donor, 'currency' => $this->currency, 'sort' => $this->sort];
    }

    protected function lastProperties(): array
    {
        return ['q', 'cities', 'tab', 'donor', 'currency'];
    }

    protected function countMatching(): int
    {
        $rows = $this->service()->rows(auth()->user(), array_map('intval', $this->cities), ['tab' => 'all'] + $this->filters());

        return count(array_filter($rows, fn (array $r) => $this->inTab($r, $this->tab)));
    }

    private function inTab(array $row, string $tab): bool
    {
        return match ($tab) {
            'open' => in_array($row['status'], ['ok', 'near'], true), 'near' => in_array($row['status'], ['near', 'empty'], true), 'expired' => $row['status'] === 'expired', default => true,
        };
    }

    protected function exportTarget(): array
    {
        return ['funding', 'funding.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();
        $access = app(AccountAccess::class);

        return $this->service()->cities($account)->contains(fn ($c) => $access->check($account, (int) $c->id, 'reports.export'));
    }

    public function exportTable(string $format): void
    {
        abort_unless($this->canExportTable(), 403);
        $this->exportList('xlsx');
    }

    protected function plainFilters(): array
    {
        return [
            'donor' => ['label' => __('funding.donor'), 'options' => array_map('strval', $this->service()->lists()['donors'])],
            'currency' => ['label' => __('funding.currency'), 'options' => array_combine(FundingTranches::CURRENCIES, FundingTranches::CURRENCIES)],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_values(array_map('strval', $key === 'donor' ? $this->donor : $this->currency));
    }

    protected function plainSet(string $key, array $values): void
    {
        $key === 'donor' ? $this->donor = $values : $this->currency = $values;
    }

    public function render(): View
    {
        $account = auth()->user();
        $all = $this->service()->rows($account, array_map('intval', $this->cities), ['tab' => 'all'] + $this->filters());
        $rows = $this->ordered(array_values(array_filter($all, fn ($r) => $this->inTab($r, $this->tab))));
        $tabs = array_map(fn ($t) => ['key' => $t, 'label' => __('funding.tabs.'.$t), 'count' => count(array_filter($all, fn ($r) => $this->inTab($r, $t))), 'active' => $t === $this->tab,
            'tone' => $t === 'near' ? 'warn' : null], self::TABS);
        $en = app()->isLocale('en');
        $cityList = $this->service()->cities($account);
        $cityMenu = $cityList->mapWithKeys(fn ($c) => [(int) $c->id => ($en && $c->name_en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
        $listBar = $this->plainBar($tabs, count($rows), $this->q, __('funding.search'), $cityMenu, $this->cities, $this->canExportTable());
        $lists = $this->service()->lists();

        return view('livewire.funding-page', ['rows' => $rows, 'picks' => ['donor' => $this->columnPick('donor'), 'currency' => $this->columnPick('currency')],
            'deleting' => $this->confirmDelete === null ? null : collect($all)->firstWhere('id', $this->confirmDelete), 'listBar' => $listBar, 'cityMenu' => $cityMenu, 'donors' => $lists['donors'],
            'groups' => $lists['groups'][(int) ($this->form['donor_id'] ?? 0)] ?? [], 'nearCount' => count(array_filter($all, fn ($r) => in_array($r['status'], ['near', 'empty'], true)))]);
    }
}
