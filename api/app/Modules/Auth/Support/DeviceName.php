<?php

namespace App\Modules\Auth\Support;

/**
 * A short name for a browser session from its User-Agent, such as "Chrome on Windows", for the devices screen.
 */
final class DeviceName
{
    private const array BROWSERS = ['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'];

    private const array SYSTEMS = ['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Mac OS' => 'macOS', 'Linux' => 'Linux'];

    public static function fromUserAgent(?string $userAgent): string
    {
        $userAgent = (string) $userAgent;
        $browser = self::first(self::BROWSERS, $userAgent);
        $system = self::first(self::SYSTEMS, $userAgent);

        return match (true) {
            $browser !== null && $system !== null => "{$browser} · {$system}",
            $browser !== null => $browser,
            $system !== null => $system,
            default => 'Web',
        };
    }

    /**
     * @param  array<string, string>  $names
     */
    private static function first(array $names, string $userAgent): ?string
    {
        foreach ($names as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                return $name;
            }
        }

        return null;
    }
}
