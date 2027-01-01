<?php

use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Foundation\Testing\TestCase;

require_once __DIR__.'/../../Forecast/Tests/Helpers.php';

/**
 * Reads iCalendar as strictly as RFC 5545 is written, for the parts that a feed has, and fails on anything else.
 *
 * @return array{properties: array<string, string>, events: array<string, array{on: string, summary: string, description: string}>} the events by UID
 */
function readCalendar(string $text): array
{
    expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue()->and($text)->toEndWith("\r\n")->and(preg_match('/(?<!\r)\n|\r(?!\n)/', $text))->toBe(0);
    foreach ($lines = explode("\r\n", substr($text, 0, -2)) as $line) {
        // No line is empty or longer than 75 octets, and none is cut inside a letter.
        expect(strlen($line))->toBeGreaterThan(0)->toBeLessThanOrEqual(75)->and(mb_check_encoding($line, 'UTF-8'))->toBeTrue();
    }

    $open = $events = $event = $properties = [];
    $components = 0;
    foreach (explode("\r\n", substr(str_replace("\r\n ", '', $text), 0, -2)) as $line) {
        expect(preg_match('/\A([A-Z0-9-]+)((?:;[A-Z0-9-]+=(?:[^\x00-\x1F\x7F";:,]+|"[^"\x00-\x1F\x7F]*"))*):([^\x00-\x08\x0A-\x1F\x7F]*)\z/u', $line, $part))->toBe(1, $line);
        [, $name, $parameters, $value] = $part;
        if ($name === 'BEGIN') {
            expect(implode('/', [...$open, $value]))->toBeIn(['VCALENDAR', 'VCALENDAR/VEVENT', 'VCALENDAR/VTIMEZONE', 'VCALENDAR/VTIMEZONE/STANDARD']);
            $open[] = $value;
            [$event, $components] = [[], $components + 1];

            continue;
        }
        if ($name === 'END') {
            expect(array_pop($open))->toBe($value);
            if ($value === 'VEVENT') {
                expect(array_keys($event))->toEqualCanonicalizing(['UID', 'DTSTAMP', 'DTSTART', 'SUMMARY', 'DESCRIPTION', 'TRANSP'])->and($events)->not->toHaveKey($event['UID'])->and($event['UID'])->toMatch('/\A[!-~]{10,200}\z/');
                $events[$event['UID']] = ['on' => $event['DTSTART'], 'summary' => $event['SUMMARY'], 'description' => $event['DESCRIPTION']];
            }

            continue;
        }
        $value = match ($name) {
            'DTSTART' => end($open) === 'VEVENT' ? readDay($value, $parameters) : $value,
            'DTSTAMP' => preg_match('/\A\d{8}T\d{6}Z\z/', $value) === 1 ? $value : test()->fail($line),
            'SUMMARY', 'DESCRIPTION', 'X-WR-CALNAME', 'PRODID' => readText($value),
            default => $value,
        };
        if ($open === ['VCALENDAR']) {
            expect($properties)->not->toHaveKey($name)->and($components)->toBe(1, 'A property of the calendar stands before its components.');
            $properties[$name] = $value;
        } else {
            expect($event)->not->toHaveKey($name);
            $event[$name] = $value;
        }
    }
    expect($open)->toBe([])->and($components)->toBeGreaterThan(1)->and($properties)->toHaveKeys(['VERSION', 'PRODID'])->and($properties['VERSION'])->toBe('2.0');

    return ['properties' => $properties, 'events' => $events];
}

function readDay(string $value, string $parameters): string
{
    expect($parameters)->toBe(';VALUE=DATE')->and(preg_match('/\A(\d{4})(\d{2})(\d{2})\z/', $value, $day))->toBe(1)->and(checkdate((int) $day[2], (int) $day[3], (int) $day[1]))->toBeTrue();

    return "{$day[1]}-{$day[2]}-{$day[3]}";
}

function readText(string $value): string
{
    expect(preg_match('/\A(?:[^\\\\;,]|\\\\[\\\\;,nN])*\z/u', $value))->toBe(1, $value);

    return (string) preg_replace_callback('/\\\\(.)/u', fn (array $sign) => strtolower($sign[1]) === 'n' ? "\n" : $sign[1], $value);
}

/** Makes a feed as a member and gives the path of its address. */
function feedOf(TestCase $test, Workspace $workspace, ?User $user = null, array $data = []): string
{
    $url = Tenants::as($test, $user ?? $workspace->owner, $workspace)->postJson('/api/v1/calendar-feeds', ['name' => 'Money', ...$data])->assertCreated()->assertContract()->json('meta.url');
    expect($url)->toMatch('#\Ahttps?://[^/]+/api/v1/ics/[A-Za-z0-9]{66}\z#');

    return (string) parse_url($url, PHP_URL_PATH);
}
