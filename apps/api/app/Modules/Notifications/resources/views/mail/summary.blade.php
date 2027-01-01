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
                            <h1 style="margin:0 0 4px;font-size:22px;line-height:1.4;">{{ $heading }}</h1>
                            <p style="margin:0 0 24px;font-size:14px;line-height:1.7;color:#475569;"><bdi>{{ $workspace }}</bdi></p>
                            @if ($money !== null)
                                <h2 style="margin:0;font-size:16px;line-height:1.7;">{{ $money['title'] }}</h2>
                                @if ($money['note'] !== null)
                                    <p style="margin:0;font-size:14px;line-height:1.7;color:#475569;">{{ $money['note'] }}</p>
                                @endif
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0;background:#F2F5FA;border-radius:12px;">
                                    <tr>
                                        {{-- Beside each other where both fit, or else one under the other: an amount never breaks. --}}
                                        <td style="padding:6px;font-size:14px;color:#475569;text-align:start;">
                                            @foreach ([[$in, $money['in'], '#0B7A4B'], [$out, $money['out'], '#0F172A']] as [$label, $amount, $color])
                                                <div style="display:inline-block;box-sizing:border-box;min-width:48%;padding:6px 10px;vertical-align:top;white-space:nowrap;">{{ $label }}<br><bdi style="font-size:18px;font-weight:700;color:{{ $color }};">{{ $amount }}</bdi></div>
                                            @endforeach
                                        </td>
                                    </tr>
                                </table>
                                @include('notifications::mail.rows', ['rows' => $money['rows'], 'more' => null])
                            @endif
                            @foreach ($sections as $section)
                                @if ($section['title'] !== '')
                                    <h2 style="margin:0;font-size:16px;line-height:1.7;">{{ $section['title'] }}</h2>
                                @endif
                                @include('notifications::mail.rows', ['rows' => $section['rows'], 'more' => $section['more']])
                            @endforeach
                            <p style="margin:0 0 24px;">
                                <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;background:#1D55E8;color:#FFFFFF;border-radius:12px;font-size:16px;font-weight:700;text-decoration:none;">{{ $action }}</a>
                            </p>
                            <p style="margin:0;font-size:12px;line-height:1.7;color:#64748B;">{{ $why }} <a href="{{ $stopUrl }}" style="color:#1D55E8;">{{ $stop }}</a><br><a href="{{ $settingsUrl }}" style="color:#1D55E8;">{{ $settings }}</a></p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
