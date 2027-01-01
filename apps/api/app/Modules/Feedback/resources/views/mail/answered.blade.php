<!DOCTYPE html>
<html lang="{{ $language }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:24px;background:#F2F5FA;font-family:Cairo,'Segoe UI',Tahoma,Arial,sans-serif;color:#0F172A;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" dir="{{ $direction }}">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#FFFFFF;border-radius:16px;">
                    <tr>
                        <td style="padding:32px;text-align:start;">
                            <p style="margin:0 0 24px;font-size:16px;font-weight:700;color:#1D55E8;">{{ $appName }}</p>
                            <h1 style="margin:0 0 16px;font-size:22px;line-height:1.4;">{{ $heading }}</h1>
                            <p style="margin:0 0 24px;font-size:14px;line-height:1.7;color:#475569;">{{ $intro }} <bdi>{{ $about }}</bdi></p>
                            <p dir="auto" style="margin:0 0 24px;padding:16px;background:#F2F5FA;border-radius:12px;font-size:16px;line-height:1.7;">{!! nl2br(e($answer)) !!}</p>
                            <p style="margin:0 0 24px;">
                                <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;background:#1D55E8;color:#FFFFFF;border-radius:12px;font-size:16px;font-weight:700;text-decoration:none;">{{ $action }}</a>
                            </p>
                            <p style="margin:0 0 24px;font-size:14px;line-height:1.7;color:#475569;">{{ $outro }}</p>
                            <p style="margin:0;font-size:12px;line-height:1.7;color:#64748B;">{{ $fallback }}<br><a href="{{ $url }}" style="color:#1D55E8;word-break:break-all;">{{ $url }}</a></p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
