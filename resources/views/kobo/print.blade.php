@php
    $locale = app()->getLocale();
    $ar = $locale === 'ar';
    $h = $form['header'];
    $submission = $form['submission'];
    $stage = $form['record']->visit_number ?? null;
    $category = fn ($c) => trans()->has('kobo.categories.'.$c) ? __('kobo.categories.'.$c) : $c;
    $person = $form['record'] ? $form['people']->firstWhere('id', (int) $form['record']->person_id) : null;
    $visitors = $form['visitors']->map(fn ($v) => $v->display_name ?: $v->kobo_name)->filter()->implode('، ');
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $ar ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('kobo.visit.paper_title') }} · {{ $h['number'] }}</title>
    <style>
        @font-face { font-family: 'Somar Sans'; src: url('/assets/fonts/SomarSans-Regular.otf') format('opentype'); font-weight: 400; }
        @font-face { font-family: 'Somar Sans'; src: url('/assets/fonts/SOMARSANS-MEDIUM.OTF') format('opentype'); font-weight: 500; }
        @font-face { font-family: 'Somar Sans'; src: url('/assets/fonts/SOMARSANS-BOLD.OTF') format('opentype'); font-weight: 700; }
        :root { color-scheme: light; --red: #be1f24; --grey: #f1f2f2; --line: #888; }
        * { box-sizing: border-box; }
        body { font-family: "Somar Sans", "Segoe UI", Tahoma, Arial, sans-serif; font-size: 10.5pt; color: #231f20; background: #fff; margin: 0; padding: 1.5rem; line-height: 1.55; }
        main { max-width: 190mm; margin: 0 auto; }
        h1 { font-size: 18pt; font-weight: 700; text-align: center; margin: .4rem 0 .2rem; }
        .form-name { text-align: center; margin: 0 0 1rem; }
        h2 { background: var(--red); color: #fff; text-align: center; font-weight: 700; font-size: 11.5pt; margin: 1rem 0 0; padding: .2rem .5rem; -webkit-print-color-adjust: exact; print-color-adjust: exact; break-after: avoid; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 1px solid var(--line); padding: .3rem .5rem; text-align: start; vertical-align: top; overflow-wrap: anywhere; white-space: pre-wrap; }
        th { font-weight: 500; background: var(--grey); -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table.rows th { width: 46%; }
        table + table { margin-top: .4rem; }
        tr { break-inside: avoid; }
        .ltr { direction: ltr; unicode-bidi: isolate; display: inline-block; }
        .sign { margin-top: 2.2rem; }
        .foot { color: #555; font-size: 9pt; margin-top: 1.2rem; }
        .bar { display: flex; gap: .75rem; margin-bottom: 1rem; }
        .bar a, .bar button { font: inherit; padding: .5rem 1rem; border: 1px solid #111; background: #fff; color: #111; border-radius: 4px; text-decoration: none; cursor: pointer; }
        @page { size: A4; margin: 10mm 12mm 14mm; }
        @media print { body { padding: 0; } .bar { display: none; } }
    </style>
</head>
<body>
<main>
    <div class="bar"><button type="button" onclick="window.print()">{{ __('kobo.visit.print_now') }}</button><a href="{{ route('kobo.visit.show', ['locale' => $locale, 'submission' => $submission->id]) }}">{{ __('kobo.visit.back_to_visit') }}</a></div>
    <h1>{{ __('kobo.visit.paper_title') }}</h1>
    <p class="form-name">{{ $submission->form_name ?: $form['form']?->form_name }}@if($form['form']) · {{ __('kobo.types.'.$form['form']->visit_type) }} · {{ $category($form['form']->visit_category) }}@endif</p>
    <table class="rows">
        <tr><th>{{ __('visits.header.number') }}</th><td><span class="ltr">{{ $h['number'] }}</span></td></tr>
        <tr><th>{{ __('visits.header.beneficiary') }}</th><td>{{ $h['beneficiary'] ?: '—' }}</td></tr>
        @if($person && $person->name !== $h['beneficiary'])<tr><th>{{ __('kobo.visit.person') }}</th><td>{{ $person->name }}</td></tr>@endif
        <tr><th>{{ __('visits.header.project') }}</th><td>{{ $h['name'] ?: '—' }}</td></tr>
        <tr><th>{{ __('visits.header.phone') }}</th><td><span class="ltr">{{ $h['phone'] ?: '—' }}</span></td></tr>
        <tr><th>{{ __('visits.header.amount') }}</th><td>{{ $h['amount'] ?? __('visits.header.no_loan') }}</td></tr>
        <tr><th>{{ __('kobo.visit.visit_date') }}</th><td><span class="ltr">{{ $form['date'] ?: '—' }}</span></td></tr>
        @if($stage)<tr><th>{{ __('kobo.stage') }}</th><td><span class="ltr">M{{ $stage }}</span></td></tr>@endif
        <tr><th>{{ __('visits.fields.visitors') }}</th><td>{{ $visitors ?: '—' }}</td></tr>
    </table>

    @forelse($sections as $name => $section)
        <h2>{{ $name }}</h2>
        @if($section['rows'] !== [])
            <table class="rows">@foreach($section['rows'] as $row)<tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] }}</td></tr>@endforeach</table>
        @endif
        @foreach($section['tables'] as $table)
            <table>
                <tr>@foreach($table['head'] as $label)<th>{{ $label }}</th>@endforeach</tr>
                @foreach($table['body'] as $line)<tr>@foreach(array_keys($table['head']) as $index)<td>{{ $line[$index] ?? '' }}</td>@endforeach</tr>@endforeach
            </table>
        @endforeach
    @empty
        <p>{{ __('kobo.visit.paper_empty') }}</p>
    @endforelse

    <p class="sign">{{ __('kobo.visit.signature') }}: ........................................</p>
    <p class="foot">{{ __('kobo.visit.printed', ['by' => auth()->user()->username, 'at' => now()->format('Y-m-d H:i')]) }}</p>
</main>
</body>
</html>
