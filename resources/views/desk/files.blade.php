{{-- X13.1: the files the account follows (it is their responsible volunteer), or every file of the cities it manages. --}}
<x-hc.card :title="__('follow.desk.title')" :flush="true">
    @php($allFiles = $files['all'])
    @if($files['can_all'])
        <x-slot:actions>
            <div class="hc-files-tabs" role="group" aria-label="{{ __('follow.desk.title') }}">
                <x-hc.button size="sm" :variant="$allFiles ? 'ghost' : 'secondary'" wire:click="showAllFiles(false)" aria-pressed="{{ $allFiles ? 'false' : 'true' }}" data-files-tab="mine">{{ __('follow.desk.mine') }}</x-hc.button>
                <x-hc.button size="sm" :variant="$allFiles ? 'secondary' : 'ghost'" wire:click="showAllFiles(true)" aria-pressed="{{ $allFiles ? 'true' : 'false' }}" data-files-tab="all">{{ __('follow.desk.all') }}</x-hc.button>
            </div>
        </x-slot:actions>
    @endif
    @if($files['rows'] === [])
        <p class="muted" style="margin:0;padding:14px 16px" data-files-empty>{{ __($allFiles ? 'follow.desk.none_all' : 'follow.desk.none') }}</p>
    @else
        <div class="hc-table-wrap">
        <table class="hc-table" data-smart="off" data-files>
            <thead><tr>
                <th>{{ __('follow.desk.project') }}</th><th>{{ __('follow.desk.next') }}</th><th>{{ __('follow.desk.state') }}</th>
                @if($allFiles)<th>{{ __('follow.desk.responsible') }}</th>@endif
                <th class="num">{{ __('follow.desk.since') }}</th>
            </tr></thead>
            <tbody>
            @foreach($files['rows'] as $row)
                <tr @class(['hc-files-urgent' => $row['urgent']]) data-file="{{ $row['id'] }}">
                    <td><a class="row-link" href="{{ route('projects.show', ['locale' => app()->getLocale(), 'project' => $row['id']]) }}#progress"><x-hc.project-number :code="$row['code']" :number="$row['number']"/></a>
                        @if($row['name'])<br><span class="muted" style="font-size:.85rem">{{ $row['name'] }}</span>@endif</td>
                    <td class="hc-files-next">{{ $row['urgent'] ? __('follow.desk.urgent') : $row['next'] }}@if(! $row['urgent'] && $row['hint'])<br><span class="muted" style="font-size:.8rem">{{ $row['hint'] }}</span>@endif<br><span class="muted num" style="font-size:.8rem">{{ __('follow.progress', ['done' => $row['done'], 'total' => $row['total']]) }}</span></td>
                    <td>{{ $row['state'] ?? __('hc.not_set') }}</td>
                    @if($allFiles)<td>{{ $row['responsible'] ?? __('follow.no_responsible') }}</td>@endif
                    <td class="num muted">{{ $row['since'] ? \Illuminate\Support\Str::limit((string) $row['since'], 10, '') : '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @if($files['total'] > count($files['rows']))<p class="muted" style="margin:0;padding:10px 16px">{{ __('follow.desk.more', ['n' => $files['total'] - count($files['rows'])]) }}</p>@endif
    @endif
    <p style="margin:0;padding:10px 16px"><a href="{{ route('follow.index', ['locale' => app()->getLocale(), 'tab' => $allFiles ? 'team' : 'mine']) }}" data-files-all>{{ __('follow.desk.view_all') }}</a></p>
</x-hc.card>
