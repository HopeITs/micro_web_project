@php($rtl = app()->getLocale() === 'ar')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ __('hc.brand') }}</title></head>
<body style="margin:0;background:#f4f4f4;font-family:Tahoma,Arial,sans-serif;color:#414042">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 12px"><tr><td align="center">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border:1px solid #e6e7e8;border-radius:12px;overflow:hidden;text-align:{{ $rtl ? 'right' : 'left' }}">
        <tr><td style="padding:20px 24px 0;font-size:16px;font-weight:bold;color:#BE1F24">{{ __('hc.brand') }} · {{ __('hc.organization') }}</td></tr>
        <tr><td style="padding:16px 24px 24px;font-size:16px;line-height:1.7;color:#414042">{{ $slot }}</td></tr>
        <tr><td style="padding:16px 24px;border-top:1px solid #e6e7e8;font-size:14px;line-height:1.6;color:#6d6e71">{{ __('account.mail_footer') }}</td></tr>
    </table>
</td></tr></table>
</body>
</html>
