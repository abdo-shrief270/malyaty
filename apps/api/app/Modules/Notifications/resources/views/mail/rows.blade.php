<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
    @foreach ($rows as $row)
        <tr>
            <td style="padding:10px 0;border-bottom:1px solid #E2E8F0;font-size:16px;line-height:1.5;text-align:start;"><bdi dir="{{ $way }}">{{ $row['name'] }}</bdi>
                @if ($row['note'] !== null)
                    <br><span style="font-size:13px;color:#475569;">{{ $row['note'] }}</span>
                @endif
            </td>
            <td style="padding:10px 0;padding-inline-start:12px;border-bottom:1px solid #E2E8F0;font-size:16px;font-weight:700;text-align:end;white-space:nowrap;vertical-align:top;"><bdi>{{ $row['amount'] }}</bdi></td>
        </tr>
    @endforeach
    @if ($more !== null)
        <tr><td colspan="2" style="padding:10px 0;font-size:14px;color:#475569;text-align:start;">{{ $more }}</td></tr>
    @endif
</table>
