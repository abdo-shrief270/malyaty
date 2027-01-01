<?php

namespace App\Modules\Notifications\Support;

use Closure;

/**
 * For a kind of notification that no event raises, because it is only a day that comes or passes. Every morning the module asks
 * for the subjects of the days it needs, and tells about each once. The lists "Coming up" and "Late" of the summaries by email
 * are made of the same.
 */
final readonly class Reminder
{
    /**
     * @param  Closure(string, string): array<string, string>  $between
     */
    private function __construct(public bool $isBefore, private Closure $between) {}

    /**
     * Before the day, by as many days as each member chose.
     *
     * @param  Closure(string, string): array<string, string>  $between  the open subjects of the bound workspace whose day is from the first
     *                                                                   to the second (Y-m-d, both included): id => day. Who may see them is asked later
     */
    public static function before(Closure $between): self
    {
        return new self(true, $between);
    }

    /**
     * After the day passed.
     *
     * @param  Closure(string, string): array<string, string>  $between  as in before()
     */
    public static function after(Closure $between): self
    {
        return new self(false, $between);
    }

    /**
     * @return array<string, string> id => day, the first day first
     */
    public function between(string $from, string $to): array
    {
        $days = ($this->between)($from, $to);
        asort($days);

        return $days;
    }
}
