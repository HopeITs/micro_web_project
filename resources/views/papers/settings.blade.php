{{-- X17.6: what a city's papers print and who signs: the city, the footer form and the signatories, each form with its own save bar. --}}
@php
    $locale = app()->getLocale();
    $en = $locale === 'en';
    $S = fn ($key) => __('papers.settings.'.$key);
    $row = $edit ? $signatories->firstWhere('id', $edit) : null;
    $val = fn ($field) => old($field, $row->{$field} ?? '');
    // The two forms share no field name, so an error belongs to one of them.
    $footerErrors = collect(\App\Services\Papers\PaperSettings::SETTING_FIELDS)->filter(fn ($f) => $errors->has($f))->count();
    $signErrors = collect(['role', ...\App\Services\Papers\PaperSettings::SIGNATORY_FIELDS])->filter(fn ($f) => $errors->has($f))->count();
@endphp
<x-layouts.hc :title="$S('title')">
    <div class="hc-pf fm st-page">
        <x-hc.back :to="route('papers.index', ['locale' => $locale])" :label="__('papers.back')"/>
        <x-form.head :title="$S('title')"/>
        <div class="fm-main">
            @if(session('status'))<x-hc.alert type="success" role="status">{{ session('status') }}</x-hc.alert>@endif

            <section class="hc-card fm-section">
                <form method="GET" action="{{ route('papers.settings', ['locale' => $locale]) }}" class="fm-grid">
                    <x-form.field :label="__('papers.city')" for="city" size="m">
                        <select id="city" name="city" class="hc-select" onchange="this.form.submit(); setTimeout(() => this.form.reset())">
                            @foreach($cities as $c)<option value="{{ $c->id }}" @selected($c->id === $city)>{{ $en ? $c->name_en : $c->name_ar }}</option>@endforeach
                        </select>
                    </x-form.field>
                </form>
                <p class="fm-note">{{ $S('intro') }}</p>
            </section>

            <div class="fm-with-bar" x-data="formPage()" x-init="touched = {{ $footerErrors ? 'true' : 'false' }}">
                <form method="POST" action="{{ route('papers.settings.save', ['locale' => $locale]) }}" class="fm-with-bar fm-main">
                    @csrf
                    <input type="hidden" name="city" value="{{ $city }}">
                    <section class="hc-card fm-section">
                        <h2>{{ $S('footer_title') }}</h2>
                        @if($footerErrors)<x-form.errors :count="$footerErrors"/>@endif
                        <div class="fm-grid">
                            @foreach(['address_ar' => 'l', 'address_en' => 'l', 'phone_1' => 's', 'phone_2' => 's', 'complaints_phone' => 's', 'office_days' => 'm', 'office_hours' => 'm'] as $f => $size)
                                <x-form.field :label="$S('f.'.$f)" :for="'s-'.$f" :size="$size" :error="$errors->first($f)">
                                    <input class="hc-input {{ str_starts_with($f, 'phone') || $f === 'complaints_phone' || $f === 'address_en' ? 'ltr' : '' }}" id="s-{{ $f }}" name="{{ $f }}" maxlength="255" value="{{ old($f, $settings[$f]) }}">
                                </x-form.field>
                            @endforeach
                            <x-form.field :label="$S('f.notes')" for="s-notes" size="w" :error="$errors->first('notes')">
                                <textarea class="hc-textarea" id="s-notes" name="notes" rows="2" maxlength="2000">{{ old('notes', $settings['notes']) }}</textarea>
                            </x-form.field>
                        </div>
                    </section>
                    <x-form.bar><x-hc.button type="submit" icon="check">{{ $S('save') }}</x-hc.button></x-form.bar>
                </form>
            </div>

            <section class="hc-l hc-l-card st-signs">
                <div class="st-group"><h2>{{ $S('signatories') }}</h2></div>
                <div class="hc-l-scroll">
                    <table class="hc-table hc-l-table" data-smart="off">
                        <thead><tr><th scope="col">{{ $S('role') }}</th><th scope="col">{{ $S('f.full_name') }}</th><th scope="col">{{ $S('valid') }}</th><th scope="col"><span class="sr-only">{{ $S('edit') }}</span></th></tr></thead>
                        <tbody>
                        @forelse($signatories as $s)
                            <tr>
                                <td>{{ $S('roles.'.$s->role) }}</td>
                                <td class="is-title"><span class="hc-l-text">{{ $s->full_name }}</span><x-list.phone-card :words="[$S('roles.'.$s->role), ($s->valid_from ?: '…').' → '.($s->valid_to ?: '…')]"/></td>
                                <td><bdi class="num" dir="ltr">{{ $s->valid_from ?: '…' }} → {{ $s->valid_to ?: '…' }}</bdi></td>
                                <td class="st-end"><a class="hc-l-btn" href="{{ route('papers.settings', ['locale' => $locale, 'city' => $city, 'signatory' => $s->id]) }}#signatory">{{ $S('edit') }}</a></td>
                            </tr>
                        @empty
                            <tr class="hc-l-empty"><td colspan="4">{{ $S('none') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="fm-with-bar" x-data="formPage()" x-init="touched = {{ $signErrors ? 'true' : 'false' }}">
                <details class="fm-fold fm-panel" id="signatory" @if($row || $signErrors) open @endif>
                    <summary><span class="fm-fold-title">{{ $row ? $S('edit_signatory') : $S('new_signatory') }}</span><x-hc.icon name="chevron" :size="18" class="chev"/></summary>
                    <form method="POST" action="{{ route('papers.settings.signatory', ['locale' => $locale]) }}" class="fm-fold-body">
                        @csrf
                        <input type="hidden" name="city" value="{{ $city }}">
                        @if($row)<input type="hidden" name="id" value="{{ $row->id }}">@endif
                        @if($signErrors)<x-form.errors :count="$signErrors"/>@endif
                        <div class="fm-grid">
                            <x-form.field :label="$S('role')" for="g-role" size="m" :error="$errors->first('role')" :required="true">
                                <select class="hc-select" id="g-role" name="role">
                                    @foreach(\App\Services\Papers\PaperSettings::ROLES as $r)<option value="{{ $r }}" @selected($val('role') === $r)>{{ $S('roles.'.$r) }}</option>@endforeach
                                </select>
                            </x-form.field>
                            @foreach(['full_name' => 'm', 'father_name' => 's', 'mother_name' => 's', 'registration_place' => 'm', 'national_number' => 's', 'id_issue_text' => 'm'] as $f => $size)
                                <x-form.field :label="$S('f.'.$f)" :for="'g-'.$f" :size="$size" :error="$errors->first($f)" :required="$f === 'full_name'">
                                    <input class="hc-input {{ $f === 'national_number' ? 'num ltr' : '' }}" id="g-{{ $f }}" name="{{ $f }}" maxlength="200" value="{{ $val($f) }}">
                                </x-form.field>
                            @endforeach
                            @foreach(['birth_date', 'valid_from', 'valid_to'] as $f)
                                <x-form.field :label="$S('f.'.$f)" :for="'g-'.$f" size="s" :error="$errors->first($f)">
                                    <input class="hc-input num ltr" type="date" id="g-{{ $f }}" name="{{ $f }}" value="{{ $val($f) }}">
                                </x-form.field>
                            @endforeach
                        </div>
                        <x-form.bar>
                            @if($row)
                                <button type="submit" form="signatory-remove" class="hc-btn hc-btn-ghost fm-danger" style="margin-inline-end:auto">{{ $S('remove') }}</button>
                                <x-hc.button variant="ghost" :href="route('papers.settings', ['locale' => $locale, 'city' => $city])">{{ $S('cancel') }}</x-hc.button>
                            @endif
                            <x-hc.button type="submit" icon="check">{{ $S('save_signatory') }}</x-hc.button>
                        </x-form.bar>
                    </form>
                </details>
            </div>
            @if($row)
                <form id="signatory-remove" method="POST" action="{{ route('papers.settings.signatory.remove', ['locale' => $locale]) }}" onsubmit="return confirm(@js($S('confirm_remove')))" hidden>
                    @csrf @method('DELETE')
                    <input type="hidden" name="city" value="{{ $city }}"><input type="hidden" name="id" value="{{ $row->id }}">
                </form>
            @endif
        </div>
    </div>
</x-layouts.hc>
