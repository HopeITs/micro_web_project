@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $cityName = fn ($c) => $c ? ($en ? $c->name_en : $c->name_ar) : '';
    $groups = collect($tasks)->groupBy(fn ($t) => in_array($t->type, ['f', 'a'], true) ? $t->type : 'o');
@endphp
<x-layouts.hc :title="__('admin.tasks_title')">
    <div class="hc-pf fm adm-page adm-tasks" x-data="formPage()">
        @include('admin._nav')
        <x-form.head :title="__('admin.tasks_title')"/>
        <p class="fm-note">{{ __('admin.tasks_intro') }}</p>

        <nav class="hc-l-tabs adm-tabs" aria-label="{{ __('admin.city') }}">
            @foreach($cities as $c)
                <a class="hc-l-tab" href="{{ route('admin.tasks', ['locale' => $locale, 'city' => $c->id]) }}" @if((int) $c->id === (int) $city->id) aria-current="page" @endif>{{ $cityName($c) }} <bdi class="adm-city-code">{{ $c->code }}</bdi></a>
            @endforeach
        </nav>

        @if($accounts->isEmpty())
            <x-hc.alert type="info">{{ __('admin.tasks_no_accounts') }}</x-hc.alert>
        @else
        <form method="POST" action="{{ route('admin.tasks.save', ['locale' => $locale]) }}" class="fm-main">@csrf
            <input type="hidden" name="city" value="{{ $city->id }}">
            @error('tasks')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
            @foreach(['f' => 'admin.tasks_funded', 'a' => 'admin.tasks_application', 'o' => 'admin.tasks_other'] as $type => $label)
                @continue(! $groups->has($type))
                <section class="hc-card fm-section">
                    <h2>{{ __($label) }} <span class="muted">{{ $cityName($city) }}</span></h2>
                    <div class="hc-table-wrap">
                    {{-- A form of ticks: rows may be searched (hidden ones are still saved), never re-ordered. --}}
                    <table class="hc-table adm-matrix" data-smart="search">
                        <thead><tr><th>{{ __('admin.task') }}</th>@foreach($accounts as $a)<th class="adm-who"><bdi class="ltr">{{ $a->username }}</bdi></th>@endforeach</tr></thead>
                        <tbody>
                        @foreach($groups[$type] as $task)
                            @php($name = $en && $task->name_en ? $task->name_en : $task->name_ar)
                            <tr>
                                <th scope="row">{{ $name }}</th>
                                @foreach($accounts as $a)
                                    <td><label class="adm-tick"><input type="checkbox" name="assign[{{ $task->id }}][]" value="{{ $a->id }}" @checked(in_array($a->id, $task->accounts, true)) aria-label="{{ $name }} — {{ $a->username }}"></label></td>
                                @endforeach
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                    </div>
                </section>
            @endforeach
            <x-form.bar :state="__('admin.tasks_hint', ['city' => $cityName($city)])"><x-hc.button type="submit" icon="check">{{ __('admin.save') }}</x-hc.button></x-form.bar>
        </form>
        @endif
    </div>
</x-layouts.hc>
