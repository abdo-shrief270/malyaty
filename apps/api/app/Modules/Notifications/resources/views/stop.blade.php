<!DOCTYPE html>
<html lang="{{ $language }}" dir="{{ $language === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
</head>
<body style="margin:0;padding:24px;background:#F2F5FA;font-family:Cairo,'Segoe UI',Tahoma,Arial,sans-serif;color:#0F172A;">
    <main style="max-width:456px;margin:0 auto;padding:32px;background:#FFFFFF;border-radius:16px;">
        <p style="margin:0 0 24px;font-size:16px;font-weight:700;color:#1D55E8;">{{ config('app.name') }}</p>
        <h1 style="margin:0 0 16px;font-size:22px;line-height:1.4;">{{ $title }}</h1>
        <p style="margin:0 0 24px;font-size:16px;line-height:1.7;">{{ $text }}</p>
        @if ($asks)
            {{-- No address: it posts to the one it was opened with, which carries the signature. --}}
            <form method="post">
                <button type="submit" style="padding:12px 24px;border:0;background:#1D55E8;color:#FFFFFF;border-radius:12px;font:inherit;font-size:16px;font-weight:700;cursor:pointer;">{{ $button }}</button>
            </form>
        @endif
        <p style="margin:24px 0 0;font-size:14px;line-height:1.7;"><a href="{{ $settingsUrl }}" style="color:#1D55E8;">{{ $settings }}</a></p>
    </main>
</body>
</html>
