<?php

namespace App\Livewire;

use App\Models\ProjectStrengthAssessment as Assessment;
use App\Services\Strength\StrengthService;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** X9.3: the project strength assessment in five steps, with the live summary and score beside the form. */
class StrengthForm extends Component
{
    /** The fields of each step (the form jumps to the first step that has an error). */
    public const STEPS = [
        1 => ['profession_type', 'experience', 'market_demand'],
        2 => ['currency', 'exchange_rate', 'annual_rent', 'setup_cost', 'monthly_operating', 'monthly_salaries', 'monthly_revenue'],
        3 => ['place_status', 'dedication'],
        4 => ['employment', 'marketing', 'license'],
        5 => ['competition', 'debt', 'debt_amount'],
    ];

    #[Locked]
    public int $projectId;

    /** @var array<string, string> the ten answers, the amounts, the currency and rate, and `lock_version` */
    public array $form = [];

    public int $step = 1;

    public string $message = '';

    public function mount(int $projectId): void
    {
        $this->projectId = $projectId;
        $this->form = app(StrengthService::class)->load(auth()->user(), $projectId);
    }

    public function go(int $step): void
    {
        $this->step = max(1, min(count(self::STEPS), $step));
    }

    public function updated(string $property): void
    {
        // "No need" for debt forces the amount to zero, as the schema note says; "needs" clears that zero so a real amount is typed.
        if ($property === 'form.debt') {
            $this->form['debt_amount'] = $this->form['debt'] === 'no_need' ? '0' : (($this->form['debt_amount'] ?? '') === '0' ? '' : ($this->form['debt_amount'] ?? ''));
        }
        if ($property === 'form.currency' && $this->form['currency'] === 'USD') {
            $this->form['exchange_rate'] = '';
        }
    }

    /** Throws the stale page away and shows the stored assessment. */
    public function reload(): void
    {
        $this->resetErrorBag();
        $this->form = app(StrengthService::class)->load(auth()->user(), $this->projectId);
        $this->message = '';
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $this->message = '';
        try {
            app(StrengthService::class)->save(auth()->user(), $this->projectId, $this->form);
        } catch (ValidationException $e) {
            $first = null;
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'lock_version' ? 'form.lock_version' : 'form.'.$field, $messages[0]);
                foreach (self::STEPS as $step => $fields) {
                    if (in_array($field, $fields, true)) {
                        $first = min($first ?? $step, $step);
                    }
                }
            }
            if ($first !== null) {
                $this->step = $first;
            }
            $this->dispatch('form-errors');

            return;
        }
        $this->form = app(StrengthService::class)->load(auth()->user(), $this->projectId);
        $this->message = __('strength.saved');
    }

    /** X9.13: the administrator deletes the assessment (StrengthService checks `strength.delete` in the project's city again), then the project page. */
    public function delete(): void
    {
        $this->resetErrorBag();
        try {
            app(StrengthService::class)->delete(auth()->user(), $this->projectId, (int) ($this->form['lock_version'] ?? 0));
        } catch (ValidationException $e) {
            $this->addError('form.lock_version', $e->errors()['lock_version'][0] ?? __('strength.errors.stale'));

            return;
        }
        session()->flash('status', __('strength.deleted'));
        $this->skipRender();
        $this->redirectRoute('projects.show', ['locale' => app()->getLocale(), 'project' => $this->projectId]);
    }

    /**
     * X9.11: what is still unanswered. The score is shown as final only when every required answer is given; until then it is provisional
     * and an axis whose answers are missing shows no mark. StrengthScoring stays the only place that scores.
     *
     * @return array{steps: array<int, array{filled: int, total: int}>, missing: int, axes: array<string, bool>}
     */
    private function progress(): array
    {
        $f = $this->form;
        $has = fn (string $key): bool => trim((string) ($f[$key] ?? '')) !== '';
        $required = self::STEPS;
        $required[2] = array_values(array_filter($required[2], fn ($k) => $k !== 'exchange_rate' || (($f['currency'] ?? 'USD') ?: 'USD') !== 'USD'));
        $required[5] = array_values(array_filter($required[5], fn ($k) => $k !== 'debt_amount' || ($f['debt'] ?? '') === 'needs'));

        $steps = [];
        $missing = 0;
        foreach ($required as $step => $keys) {
            $filled = count(array_filter($keys, $has));
            $steps[$step] = ['filled' => $filled, 'total' => count($keys)];
            $missing += count($keys) - $filled;
        }
        $money = fn (): bool => count(array_filter($required[2], $has)) === count($required[2]);
        $axes = [
            'experience' => $has('profession_type') && $has('experience'),
            'financial' => $money(), 'breakeven' => $money(), 'payback' => $money(), 'food_basket_profit' => $money(),
            'place' => $has('place_status') && (($f['place_status'] ?? '') !== 'rent' || $money()),
            'market' => $has('market_demand'),
            'debt' => $has('debt') && (($f['debt'] ?? '') !== 'needs' || ($has('debt_amount') && $money())),
        ];
        foreach (['dedication', 'employment', 'marketing', 'license', 'competition'] as $key) {
            $axes[$key] = $has($key);
        }

        return ['steps' => $steps, 'missing' => $missing, 'axes' => $axes];
    }

    public function render(): View
    {
        $service = app(StrengthService::class);
        $account = auth()->user();
        $project = $service->project($account, $this->projectId);
        $result = $service->score($this->form);
        $exists = ($this->form['lock_version'] ?? '0') !== '0';

        return view('livewire.strength-form', [
            'header' => $service->header($project),
            'editable' => $service->canWrite($account, (int) $project->city_id),
            'canDelete' => $exists && $service->canDelete($account, (int) $project->city_id),
            'exists' => $exists,
            'result' => $result,
            'progress' => $this->progress(),
            'choices' => Assessment::CHOICES,
            'similar' => $service->similarFunded($project),
        ]);
    }
}
