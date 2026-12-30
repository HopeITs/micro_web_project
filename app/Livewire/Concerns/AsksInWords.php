<?php

namespace App\Livewire\Concerns;

use App\Models\City;
use App\Services\Ask\PlainAsk;
use Livewire\Attributes\Locked;

/**
 * X7 T11b: «اسأل» for a list with its own query (HasPlainListBar / HasVisitListBar use it). The search box is read as a question by PlainAsk
 * (local, rule based, nothing stored): the filters, the tab, the cities and the date range the words name are applied through the list's own
 * setters, the words left over stay in the search box, and a short note says what was understood. Only choices the list offers can be set.
 *
 * The list's own menu (tabs and cities, as last drawn) is kept in a locked property so the question is read against exactly what the user sees.
 */
trait AsksInWords
{
    public string $askNote = '';

    /** @var array{tabs: array<string, array{label: string, active: bool}>, cities: array<string, string>} what the bar showed last (not changeable from the browser) */
    #[Locked]
    public array $askMenu = ['tabs' => [], 'cities' => []];

    /** @return array<string, array{label: string, type?: string, options?: array<int|string, string>}> */
    abstract protected function askFilters(): array;

    /** @param  list<string>  $values */
    abstract protected function askSetFilter(string $key, array $values): void;

    /** Typing in the search box drops the old note. */
    public function updatedAsksInWords(string $name): void
    {
        if (in_array($name, ['search', 'q'], true)) {
            $this->askNote = '';
        }
    }

    protected function askSearchProperty(): string
    {
        return property_exists($this, 'search') ? 'search' : 'q';
    }

    /** What the bar draws for the ask: the button needs a search box and something to ask about; the menu is remembered for the next question. */
    protected function askBar(array $tabs, array $cities, bool $hasSearch, bool $hasFilters): array
    {
        $hasSearch = $hasSearch && property_exists($this, $this->askSearchProperty()); // the statistics pages have no search box
        $menu = ['tabs' => [], 'cities' => []];
        foreach ($tabs as $tab) {
            if ($tab['key'] !== 'all') {
                $menu['tabs'][(string) $tab['key']] = ['label' => (string) $tab['label'], 'active' => (bool) $tab['active']];
            }
        }
        foreach ($cities as $id => $label) {
            $menu['cities'][(string) $id] = (string) $label;
        }
        $this->askMenu = $menu;

        return ['can_ask' => $hasSearch && ($hasFilters || $menu['tabs'] !== [] || count($menu['cities']) > 1), 'ask_note' => $this->askNote,
            'ask_hint' => $hasSearch ? $this->askHint() : ''];
    }

    /** What the words being typed would become, before they are applied (<x-list.ask-hint>); '' when nothing is understood. */
    private function askHint(): string
    {
        $words = trim(mb_substr((string) $this->{$this->askSearchProperty()}, 0, PlainAsk::MAX_LENGTH));
        if (mb_strlen($words) < 3 || preg_match('/\pL{2}/u', $words) !== 1) {
            return '';
        }
        $filters = $this->askFilters();
        $cities = count($this->askMenu['cities']) > 1 ? $this->askCityNames($this->askMenu['cities']) : [];
        $read = app(PlainAsk::class)->read($words, $filters, array_map(fn ($t) => $t['label'], $this->askMenu['tabs']), $cities);

        return $read['understood'] ? implode(app()->isLocale('en') ? ', ' : '، ', $this->askSaid($read, $filters)) : '';
    }

    /** @return list<string> what was read, in the list's own words */
    private function askSaid(array $read, array $filters): array
    {
        $sep = app()->isLocale('en') ? ', ' : '، ';
        $said = [];
        foreach ($read['picks'] as $key => $values) {
            $options = $filters[$key]['options'] ?? [];
            $values = empty($filters[$key]['exclusive']) ? $values : array_slice($values, 0, 1);
            $said[] = $filters[$key]['label'].': '.implode($sep, array_map(fn ($v) => (string) ($options[$v] ?? $v), $values));
        }
        foreach ($read['dates'] as $key => [$from, $to]) {
            $said[] = $filters[$key]['label'].': '.($from !== '' && $to !== '' ? $from.' – '.$to : ($from !== '' ? '≥ '.$from : '≤ '.$to));
        }
        if ($read['tab'] !== null) {
            $said[] = $this->askMenu['tabs'][$read['tab']]['label'];
        }
        if ($read['cities'] !== []) {
            $said[] = __('hc.cities').': '.implode($sep, array_map(fn ($id) => $this->askMenu['cities'][$id] ?? $id, $read['cities']));
        }

        return $said;
    }

    public function askSearch(): void
    {
        $this->askNote = '';
        $prop = $this->askSearchProperty();
        $question = trim(mb_substr((string) $this->{$prop}, 0, PlainAsk::MAX_LENGTH));
        if ($question === '') {
            return;
        }
        $filters = $this->askFilters();
        $tabs = array_map(fn ($t) => $t['label'], $this->askMenu['tabs']);
        $cities = count($this->askMenu['cities']) > 1 ? $this->askCityNames($this->askMenu['cities']) : [];
        $read = app(PlainAsk::class)->read($question, $filters, $tabs, $cities);
        $sep = app()->isLocale('en') ? ', ' : '، ';
        if (! $read['understood']) {
            $this->askNote = __('hc.list_bar.ask_nothing');

            return;
        }

        $said = $this->askSaid($read, $filters);
        foreach ($read['picks'] as $key => $values) {
            if (! empty($filters[$key]['exclusive'])) {
                $values = array_slice($values, 0, 1);
            }
            $this->askSetFilter($key, $values);
        }
        foreach ($read['dates'] as $key => [$from, $to]) {
            $this->askSetFilter($key, [$from, $to]);
        }
        if ($read['tab'] !== null) {
            if (! ($this->askMenu['tabs'][$read['tab']]['active'] ?? false)) {
                $this->selectTab($read['tab']);
            }
        }
        if ($read['cities'] !== []) {
            $chosen = array_map('strval', (array) ($this->cities ?? []));
            foreach (array_diff($chosen, $read['cities']) as $drop) {
                $this->toggleCity((int) $drop);
            }
            foreach (array_diff($read['cities'], $chosen) as $add) {
                $this->toggleCity((int) $add);
            }
        }

        $this->{$prop} = $read['left'];
        $this->askNote = __('hc.list_bar.ask_understood').' '.implode($sep, $said).'.'
            .($read['left'] !== '' ? ' '.__('hc.list_bar.ask_left', ['text' => $read['left']]) : '');
        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    /**
     * Every name a menu city answers to (Arabic and English name and its code), read only for the ids the menu itself holds.
     *
     * @param  array<string, string>  $menu  city id => the label of the menu
     * @return array<string, list<string>>
     */
    private function askCityNames(array $menu): array
    {
        $names = [];
        foreach ($menu as $id => $label) {
            $names[(string) $id] = [$label, ...explode(' · ', $label)];
        }
        foreach (City::query()->whereIn('id', array_map('intval', array_keys($menu)))->get(['id', 'name_ar', 'name_en', 'code']) as $city) {
            array_push($names[(string) $city->id], (string) $city->name_ar, (string) $city->name_en, (string) $city->code);
        }

        return array_map(fn ($list) => array_values(array_unique(array_filter($list, fn ($n) => $n !== ''))), $names);
    }
}
