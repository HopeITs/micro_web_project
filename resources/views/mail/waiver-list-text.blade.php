{{ __('finance.waivers.mail_intro', ['period' => $period, 'lines' => $lines]) }}

{{ __('finance.waivers.reason') }}: {{ $reason }}
@if($messageText !== '')

{{ $messageText }}
@endif
@unless($withPhones)

{{ __('finance.waivers.mail_no_phones') }}
@endunless

{{ __('finance.waivers.mail_footer') }}
