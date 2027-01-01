<?php

namespace App\Modules\Reports\Files;

use App\Modules\Kernel\Money\Money;
use RuntimeException;

/**
 * UTF-8 with a mark that says so, without which Excel garbles Arabic. The first line names the columns, so other programs read it too; what was lent
 * and borrowed comes after an empty line.
 */
final class CsvWriter
{
    public function __construct(private readonly Words $words) {}

    public function write(ReportTable $table): string
    {
        $lines = [array_map(fn (Column $column): string => $column->kind === Kind::Share ? "{$column->name} (%)" : $column->name, $table->columns)];
        foreach ($table->rows as $row) {
            $lines[] = array_map($this->cell(...), $row, $table->columns);
        }
        if ($table->total !== null) {
            $lines[] = array_map(fn (string|int|Money|null $cell, int $at): string => $this->cell($cell, $at === 0 ? null : $table->columns[$at]), $table->total, array_keys($table->total));
        }
        if ($table->handedOver !== []) {
            $lines = [...$lines, [], [__('reports::custom.handed_title'), __('reports::custom.handed_note')]];
            foreach ($table->handedOver as [$name, $amount]) {
                $lines[] = [self::text($name), $this->words->decimal($amount)];
            }
        }

        $file = fopen('php://temp', 'w+b');
        if ($file === false) {
            throw new RuntimeException('Could not write the CSV of a report.');
        }
        fwrite($file, "\u{FEFF}");
        foreach ($lines as $line) {
            $line === [] ? fwrite($file, "\n") : fputcsv($file, $line, ',', '"', '');
        }
        rewind($file);
        $csv = (string) stream_get_contents($file);
        fclose($file);

        return $csv;
    }

    private function cell(string|int|Money|null $cell, ?Column $column): string
    {
        return match (true) {
            $cell === null => '',
            $cell instanceof Money => $this->words->decimal($cell),
            is_int($cell) => Words::percent($cell),
            $column?->kind === Kind::Month => substr($cell, 0, 7),
            $column?->kind === Kind::Day => $cell,
            default => self::text($cell),
        };
    }

    /** With an apostrophe in front where a spreadsheet would run it. */
    private static function text(string $text): string
    {
        return Words::looksLikeFormula($text) ? "'{$text}" : $text;
    }
}
