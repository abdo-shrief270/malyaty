<?php

namespace App\Modules\Calendar\Support;

/** Writes iCalendar (RFC 5545) with all-day events. The same events on the same day give the same text. */
final class ICalendar
{
    /** Octets in a line, without the end of it (§3.1). */
    private const int LINE = 75;

    /**
     * @param  string  $language  the language of the events
     * @param  string  $today  Y-m-d, in the place of a time at which it was written
     * @param  list<array{uid: string, on: string, summary: string, description: string}>  $events
     */
    public static function write(string $name, string $language, string $today, array $events): string
    {
        $stamp = str_replace('-', '', $today).'T000000Z';
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:'.self::text('-//'.config('app.name').'//Calendar//'.strtoupper($language)),
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::text($name),
            'REFRESH-INTERVAL;VALUE=DURATION:PT12H',
            'X-PUBLISHED-TTL:PT12H',
        ];
        foreach ($events as $event) {
            array_push($lines,
                'BEGIN:VEVENT',
                'UID:'.$event['uid'],
                'DTSTAMP:'.$stamp,
                'DTSTART;VALUE=DATE:'.str_replace('-', '', $event['on']),
                "SUMMARY;LANGUAGE={$language}:".self::text($event['summary']),
                "DESCRIPTION;LANGUAGE={$language}:".self::text($event['description']),
                // Nobody is busy because of a bill.
                'TRANSP:TRANSPARENT',
                'END:VEVENT',
            );
        }
        if ($events === []) {
            // A calendar needs at least one component (§3.6).
            array_push($lines, 'BEGIN:VTIMEZONE', 'TZID:UTC', 'BEGIN:STANDARD', 'DTSTART:19700101T000000', 'TZOFFSETFROM:+0000', 'TZOFFSETTO:+0000', 'END:STANDARD', 'END:VTIMEZONE');
        }
        $lines[] = 'END:VCALENDAR';

        return implode('', array_map(self::fold(...), $lines));
    }

    /** TEXT (§3.3.11). Other signs that control something are not allowed in it. */
    private static function text(string $text): string
    {
        $text = (string) preg_replace('/(?!\n)\p{Cc}/u', '', str_replace(["\r\n", "\r"], "\n", $text));

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $text);
    }

    /** A longer line goes on in the next one after a space, which counts. No letter of more than one octet is cut. */
    private static function fold(string $line): string
    {
        $folded = '';
        while (strlen($line) > self::LINE) {
            $part = mb_strcut($line, 0, self::LINE, 'UTF-8');
            $folded .= $part."\r\n";
            $line = ' '.substr($line, strlen($part));
        }

        return $folded.$line."\r\n";
    }
}
