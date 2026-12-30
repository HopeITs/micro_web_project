<x-mail-layout>
    <p style="margin:0 0 12px">{{ __('account.mail_code_intro') }}</p>
    <p style="margin:20px 0;padding:14px;border:1px solid #e6e7e8;border-radius:10px;text-align:center;font-size:28px;letter-spacing:8px;font-weight:bold;direction:ltr">{{ $code }}</p>
    <p style="margin:0 0 12px">{{ __('account.mail_code_expiry', ['minutes' => $minutes]) }}</p>
    <p style="margin:16px 0 0;font-size:14px;line-height:1.6;color:#6d6e71">{{ __('account.mail_not_you') }}</p>
</x-mail-layout>
