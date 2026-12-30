{{-- X10 T6: one question of the offline form (twin of livewire/partials/kobo-field.blade.php). Alpine scope: ed, g (repeat group or null), i (row or null), f (field). --}}
<div class="hc-field">
    <template x-if="ed.lockedAuto(f)">
        <div>
            <label class="hc-label" :for="ed.id(g, i, f)" x-text="f.label"></label>
            <input class="hc-input" :id="ed.id(g, i, f)" :value="ed.lockedAuto(f).text" readonly>
            <p class="hc-hint">{{ __('kobo.visit.from_file') }}</p>
        </div>
    </template>
    <template x-if="!ed.lockedAuto(f)">
        <div>
            <template x-if="ed.controls[f.index] === 'checks' || ed.controls[f.index] === 'radio'">
                <span class="hc-label" :id="ed.id(g, i, f) + '-l'"><span x-text="f.label"></span><span class="req" aria-hidden="true" x-show="ed.required(f)">*</span></span>
            </template>
            <template x-if="ed.controls[f.index] !== 'checks' && ed.controls[f.index] !== 'radio'">
                <label class="hc-label" :for="ed.id(g, i, f)"><span x-text="f.label"></span><span class="req" aria-hidden="true" x-show="ed.required(f)">*</span></label>
            </template>

            <template x-if="ed.controls[f.index] === 'checks'">
                <div class="fm-checks" role="group" :aria-labelledby="ed.id(g, i, f) + '-l'">
                    <template x-for="c in f.choices" :key="c.code">
                        <label class="hc-check"><input type="checkbox" :value="c.code" :checked="ed.has(g, i, f, c.code)" @change="ed.toggle(g, i, f, c.code, $event.target.checked)"> <span x-text="c.label"></span></label>
                    </template>
                </div>
            </template>
            <template x-if="ed.controls[f.index] === 'radio'">
                <div class="hc-choice" role="radiogroup" :aria-labelledby="ed.id(g, i, f) + '-l'">
                    <template x-for="c in f.choices" :key="c.code">
                        <label><input type="radio" :name="ed.id(g, i, f)" :value="c.code" :checked="String(ed.get(g, i, f)) === String(c.code)" @change="ed.set(g, i, f, String(c.code))"> <span x-text="c.label"></span></label>
                    </template>
                </div>
            </template>
            <template x-if="ed.controls[f.index] === 'select'">
                <select class="hc-select" :id="ed.id(g, i, f)" @change="ed.set(g, i, f, $event.target.value)">
                    <option value="">—</option>
                    <template x-for="c in f.choices" :key="c.code">
                        <option :value="c.code" :selected="String(ed.get(g, i, f)) === String(c.code)" x-text="c.label"></option>
                    </template>
                </select>
            </template>
            <template x-if="ed.controls[f.index] === 'number'">
                <div>
                    <input class="hc-input num ltr" :id="ed.id(g, i, f)" :inputmode="f.kind === 'integer' ? 'numeric' : 'decimal'" :value="ed.get(g, i, f)" @input="ed.setNumber($event, g, i, f)" autocomplete="off">
                    <template x-if="ed.numHint[ed.key(g, i, f)]"><p class="hc-error" role="status">{{ __('kobo.visit.digits_only') }}</p></template>
                </div>
            </template>
            <template x-if="ed.controls[f.index] === 'date'">
                <input class="hc-input num ltr" type="date" :id="ed.id(g, i, f)" :value="ed.get(g, i, f)" @change="ed.set(g, i, f, $event.target.value)">
            </template>
            <template x-if="ed.controls[f.index] === 'geopoint'">
                <div class="fm-geo">
                    <input class="hc-input ltr" :id="ed.id(g, i, f)" :value="ed.get(g, i, f)" @input="ed.set(g, i, f, $event.target.value)" placeholder="{{ __('kobo.visit.geopoint') }}" autocomplete="off">
                    <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="ed.locate(g, i, f); touched = true" :disabled="ed.locating === ed.key(g, i, f)">{{ __('kobo.visit.locate') }}</button>
                    <template x-if="ed.locateFailed === ed.key(g, i, f)"><span class="hc-error">{{ __('kobo.visit.locate_failed') }}</span></template>
                </div>
            </template>
            <template x-if="ed.controls[f.index] === 'textarea'">
                <textarea class="hc-textarea" rows="3" :id="ed.id(g, i, f)" :value="ed.get(g, i, f)" @input="ed.set(g, i, f, $event.target.value)"></textarea>
            </template>
            <template x-if="ed.controls[f.index] === 'text' || ed.controls[f.index] === 'digits'">
                <input class="hc-input" :id="ed.id(g, i, f)" :inputmode="ed.controls[f.index] === 'digits' ? 'numeric' : 'text'" :value="ed.get(g, i, f)" @input="ed.set(g, i, f, $event.target.value)" autocomplete="off">
            </template>
            <p class="hc-hint" x-show="ed.prefilled(f)" x-cloak>{{ __('kobo.visit.prefilled') }}</p>
        </div>
    </template>
    <p class="hc-hint" x-show="ed.rule(f).hint" x-text="ed.rule(f).hint" x-cloak></p>
    <template x-if="ed.msg(g, i, f)"><p class="hc-error" role="alert" x-text="ed.msg(g, i, f)"></p></template>
</div>
