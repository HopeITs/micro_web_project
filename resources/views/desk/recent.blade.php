<x-hc.card :title="__('hc.recent')" :flush="true">
    <x-slot:actions><x-hc.button variant="ghost" size="sm" :href="route('projects.index', ['locale' => app()->getLocale()])">{{ __('hc.all_projects') }}</x-hc.button></x-slot:actions>
    <div class="hc-table-wrap">
    {{-- Only the latest few projects: searching them here would mislead. --}}
    <table class="hc-table" data-smart="off">
        <tbody>
        @foreach($recent as $p)
            @php($person = $p->projectApplicants->first()?->person)
            <tr>
                <td><a class="row-link" href="{{ route('projects.show', ['locale' => app()->getLocale(), 'project' => $p->id]) }}"><x-hc.project-number :code="$p->city->code" :number="$p->project_number"/></a></td>
                <td>{{ $person ? $person->first_name.' '.$person->last_name : __('hc.not_set') }}<br><span class="muted" style="font-size:.85rem">{{ $p->name }}</span></td>
                <td class="num muted">{{ $p->request_date?->format('Y-m-d') }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</x-hc.card>
