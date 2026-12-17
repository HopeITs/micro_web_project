<x-mail-layout>
    <p style="margin:0 0 12px">{{ __('finance.waivers.mail_intro', ['period' => $period, 'lines' => $lines]) }}</p>
    <p style="margin:0 0 12px"><strong>{{ __('finance.waivers.reason') }}:</strong> {{ $reason }}</p>
    @if($messageText !== '')<p style="margin:16px 0;white-space:pre-line">{{ $messageText }}</p>@endif
    @unless($withPhones)<p style="margin:0 0 12px;font-size:13px;color:#6b6670">{{ __('finance.waivers.mail_no_phones') }}</p>@endunless
    <p style="margin:16px 0 0;font-size:13px;color:#6b6670">{{ __('finance.waivers.mail_footer') }}</p>
</x-mail-layout>
