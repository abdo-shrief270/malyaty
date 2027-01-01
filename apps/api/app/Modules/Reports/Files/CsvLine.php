<?php

namespace App\Modules\Reports\Files;

use RuntimeException;

/**
 * A line of a CSV file with commas, that is safe as well where a spreadsheet splits it at semicolons or tabs. In many countries Excel does that with any
 * .csv: a quote in the middle of what it takes for a field is a letter to it, so a name can begin a field of its own anywhere. Also for AccountData.
 */
final class CsvLine
{
    /**
     * What somebody typed, with an apostrophe in front of each part that a spreadsheet would run as a formula.
     */
    public static function text(string $text): string
    {
        $parts = preg_split('/([;\t\r\n])/', $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [];
        // A quote in front of it does not help: the spreadsheet takes that one away.
        $safe = implode('', array_map(fn (string $part): string => preg_match('/^[\s"]*[=+\-@＝＋－＠]/u', $part) === 1 ? "'{$part}" : $part, $parts));

        return preg_match('/^[\t\r\n]/', $safe) === 1 ? "'{$safe}" : $safe;
    }

    /**
     * @param  resource  $file
     * @param  list<string>  $cells  the typed ones have been through text()
     */
    public static function write($file, array $cells): void
    {
        // fputcsv() leaves a semicolon without quotes.
        $line = implode(',', array_map(fn (string $cell): string => preg_match('/[",;\s]/', $cell) === 1 ? '"'.str_replace('"', '""', $cell).'"' : $cell, $cells))."\n";
        if (fwrite($file, $line) !== strlen($line)) {
            throw new RuntimeException('Could not write a line of a CSV file.');
        }
    }
}
