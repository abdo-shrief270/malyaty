<?php

namespace App\Modules\AccountData\Support;

use App\Modules\Kernel\Money\Money;
use RuntimeException;

/**
 * One CSV file that opens in a spreadsheet as it should: UTF-8 with a mark that says so (without it Excel garbles Arabic),
 * and no cell that a spreadsheet would run as a formula, because names and notes can come from other people.
 */
final class Csv
{
    /** @var resource */
    private $handle;

    /**
     * @param  list<string>  $headers
     */
    public function __construct(public readonly string $path, array $headers)
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Could not write a file of the export.');
        }
        $this->handle = $handle;
        fwrite($this->handle, "\u{FEFF}");
        $this->add($headers);
    }

    /**
     * @param  list<string|int|bool|null>  $cells
     */
    public function add(array $cells): void
    {
        if (fputcsv($this->handle, array_map(self::cell(...), $cells), ',', '"', '') === false) {
            throw new RuntimeException('Could not write a file of the export.');
        }
    }

    public function close(): void
    {
        fclose($this->handle);
    }

    /** 1050 piastres are `10.50`: plain digits with a dot, which every spreadsheet reads as a number. */
    public static function amount(Money|int $amount, int $minorUnit): string
    {
        $minor = $amount instanceof Money ? $amount->amount : $amount;
        $digits = str_pad((string) abs($minor), $minorUnit + 1, '0', STR_PAD_LEFT);
        $sign = $minor < 0 ? '-' : '';

        return $minorUnit === 0 ? $sign.$digits : $sign.substr($digits, 0, -$minorUnit).'.'.substr($digits, -$minorUnit);
    }

    private static function cell(string|int|bool|null $value): string
    {
        if (is_bool($value)) {
            return (string) __($value ? 'account_data::export.yes' : 'account_data::export.no');
        }
        $text = (string) $value;

        // A number may start with a minus. Anything else that starts like a formula gets an apostrophe in front.
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 && preg_match('/^-?\d+(\.\d+)?$/', $text) !== 1 ? "'".$text : $text;
    }
}
