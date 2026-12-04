{{-- X10 T6: one question of the offline form (twin of livewire/partials/kobo-field.blade.php). Alpine scope: ed, g (repeat group or null), i (row or null), f (field). --}}
<div class="hc-field">
    <template x-if="ed.lockedAuto(f)">
        <div>
            <label class="hc-label" :for="ed.id(g, i, f)" x-text="f.label"></label>
            <input class="hc-input" :id="ed.id(g, i, f)" :value="ed.lockedAuto(f).text" readonly>
            <p class="hc-hint" style="margin:4px 0 0">{{ __('kobo.visit.from_file') }}</p>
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
                <div class="hc-choice" role="group" :aria-labelledby="ed.id(g, i, f) + '-l'">
                    <template x-for="c in f.choices" :key="c.code">
                        <label><input type="checkbox" :value="c.code" :checked="ed.has(g, i, f, c.code)" @change="ed.toggle(g, i, f, c.code, $event.target.checked)"> <span x-text="c.label"></span></label>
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
                    <p class="hc-error" role="status" x-show="ed.numHint[ed.key(g, i, f)]" x-cloak>{{ __('kobo.visit.digits_only') }}</p>
                </div>
            </template>
            <template x-if="ed.controls[f.index] === 'date'">
                <input class="hc-input num ltr" type="date" :id="ed.id(g, i, f)" :value="ed.get(g, i, f)" @change="ed.set(g, i, f, $event.target.value)">
            </template>
            <template x-if="ed.controls[f.index] === 'geopoint'">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <input class="hc-input ltr" style="flex:1 1 180px" :id="ed.id(g, i, f)" :value="ed.get(g, i, f)" @input="ed.set(g, i, f, $event.target.value)" placeholder="{{ __('kobo.visit.geopoint') }}" autocomplete="off">
                    <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" @click="ed.locate(g, i, f)" :disabled="ed.locating === ed.key(g, i, f)">{{ __('kobo.visit.locate') }}</button>
                    <span class="hc-error" x-show="ed.locateFailed === ed.key(g, i, f)" x-cloak>{{ __('kobo.visit.locate_failed') }}</span>
                </div>
            </template>
            <template x-if="ed.controls[f.index] === 'textarea'">
                <textarea class="hc-textarea" rows="3" :id="ed.id(g, i, f)" :value="ed.get(g, i, f)" @input="ed.set(g, i, f, $event.target.value)"></textarea>
            </template>
            <template x-if="ed.controls[f.index] === 'text' || ed.controls[f.index] === 'digits'">
                <input class="hc-input" :id="ed.id(g, i, f)" :inputmode="ed.controls[f.index] === 'digits' ? 'numeric' : 'text'" :value="ed.get(g, i, f)" @input="ed.set(g, i, f, $event.target.value)" autocomplete="off">
            </template>
            <p class="hc-hint" style="margin:4px 0 0" x-show="ed.prefilled(f)" x-cloak>{{ __('kobo.visit.prefilled') }}</p>
        </div>
    </template>
    <p class="hc-hint" style="margin:4px 0 0" x-show="ed.rule(f).hint" x-text="ed.rule(f).hint" x-cloak></p>
    <p class="hc-error" role="alert" x-show="ed.msg(g, i, f)" x-text="ed.msg(g, i, f)" x-cloak></p>
</div>
