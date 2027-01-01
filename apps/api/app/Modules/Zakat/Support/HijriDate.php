<?php

namespace App\Modules\Zakat\Support;

use DateTimeImmutable;
use DateTimeZone;
use IntlCalendar;
use IntlDateFormatter;
use JsonSerializable;

/** A day by the Umm al-Qura calendar, in which a month begins as it does for the Saudi government. */
final readonly class HijriDate implements JsonSerializable
{
    public function __construct(public int $year, public int $month, public int $day) {}

    /**
     * @param  string  $day  Y-m-d, a gregorian one
     */
    public static function of(string $day): self
    {
        $calendar = self::calendar();
        $calendar->setTime(self::noon($day) * 1000);

        return new self((int) $calendar->get(IntlCalendar::FIELD_YEAR), (int) $calendar->get(IntlCalendar::FIELD_MONTH) + 1, (int) $calendar->get(IntlCalendar::FIELD_DAY_OF_MONTH));
    }

    /** The same day of another year, or the last of the month when it is shorter then. As a gregorian day, Y-m-d. */
    public function inYear(int $year): string
    {
        $calendar = self::calendar();
        $calendar->clear();
        $calendar->set($year, $this->month - 1, 1, 12, 0);
        $calendar->set(IntlCalendar::FIELD_DAY_OF_MONTH, min($this->day, (int) $calendar->getActualMaximum(IntlCalendar::FIELD_DAY_OF_MONTH)));

        return gmdate('Y-m-d', intdiv((int) $calendar->getTime(), 1000));
    }

    /**
     * @return array{year: int, month: int, day: int, text: string}
     */
    public function jsonSerialize(): array
    {
        $locale = app()->getLocale();
        $format = new IntlDateFormatter("{$locale}@calendar=islamic-umalqura;numbers=latn", IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', IntlDateFormatter::TRADITIONAL, 'd MMMM y');

        return ['year' => $this->year, 'month' => $this->month, 'day' => $this->day, 'text' => (string) $format->format(self::noon($this->inYear($this->year)))];
    }

    private static function calendar(): IntlCalendar
    {
        return IntlCalendar::createInstance('UTC', 'en@calendar=islamic-umalqura');
    }

    private static function noon(string $day): int
    {
        return (new DateTimeImmutable($day.' 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
    }
}
