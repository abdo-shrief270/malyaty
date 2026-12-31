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
                            <h1 dir="auto" style="margin:0 0 16px;font-size:22px;line-height:1.4;">{{ $business }}</h1>
                            <p dir="auto" style="margin:0 0 24px;font-size:16px;line-height:1.7;">{!! nl2br(e($body)) !!}</p>
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;background:#F2F5FA;border-radius:12px;">
                                @foreach ($rows as [$label, $value])
                                    <tr>
                                        <td style="padding:8px 16px;font-size:14px;color:#475569;text-align:start;">{{ $label }}</td>
                                        <td style="padding:8px 16px;font-size:16px;font-weight:700;text-align:end;"><bdi>{{ $value }}</bdi></td>
                                    </tr>
                                @endforeach
                            </table>
                            <p style="margin:0 0 24px;font-size:14px;line-height:1.7;color:#475569;">{{ $attached }}</p>
                            <p style="margin:0;font-size:12px;line-height:1.7;color:#64748B;">{{ $through }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
