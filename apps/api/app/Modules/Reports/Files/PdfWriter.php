<?php

namespace App\Modules\Reports\Files;

use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Pdf\PdfRenderer;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\CustomReport;
use App\Modules\Tenancy\Models\Workspace;
use Carbon\CarbonImmutable;

/** A4, with the fonts of the app. Everything in it is text, and nothing of it is a template. */
final class PdfWriter
{
    private const string TEMPLATE = __DIR__.'/../resources/pdf/report.typ';

    public function __construct(private readonly PdfRenderer $pdf, private readonly Words $words, private readonly WorkspaceContext $context) {}

    public function write(ReportTable $table): string
    {
        $workspace = Workspace::query()->findOrFail($this->context->requireId());
        $columns = $table->columns;

        return $this->pdf->render(self::TEMPLATE, [
            'language' => app()->getLocale(),
            'title' => $table->title,
            'workspace' => self::typed($workspace->name),
            'facts' => array_map(fn (array $fact): array => [$fact[0], self::typed($fact[1])], $table->facts),
            'columns' => array_map(fn (Column $column): string => $column->name, $columns),
            'rows' => array_map(fn (array $row): array => array_map(fn (string|int|Money|null $cell, Column $column): array => $this->cell($cell, $column->kind), $row, $columns), $table->rows),
            'bars' => $table->bar === null ? null : self::bars(array_column($table->rows, $table->bar)),
            'total' => $table->total === null ? null : array_map(fn (string|int|Money|null $cell): array => $this->cell($cell, Kind::Text), $table->total),
            'note' => $table->note,
            'handed_over' => array_map(fn (array $one): array => [self::typed($one[0]), $this->words->amount($one[1])], $table->handedOver),
            'currency' => $this->words->currency($workspace->base_currency),
            'labels' => [
                'handed_title' => __('reports::custom.handed_title'), 'handed_note' => __('reports::custom.handed_note'),
                'made' => __('reports::custom.made', ['app' => (string) config('app.name'), 'day' => $this->words->day(CarbonImmutable::now($workspace->timezone)->toDateString())]),
            ],
        ]);
    }

    /** @return array{text: string, dir: 'ltr'|'rtl'} */
    private function cell(string|int|Money|null $cell, Kind $kind): array
    {
        return match (true) {
            $cell === null => self::typed(''),
            $cell instanceof Money => self::typed($this->words->amount($cell)),
            // Whole ones, as on the screen.
            is_int($cell) => self::typed(Words::percent($cell, 0).'%'),
            $kind === Kind::Month => self::typed(CustomReport::month($cell)),
            $kind === Kind::Day => self::typed($this->words->day($cell)),
            default => self::typed($cell),
        };
    }

    /**
     * In the direction of its own first letter, whatever the report is in. Marks that somebody pasted along would turn around what follows, and a
     * word without an end would run over the next column.
     *
     * @return array{text: string, dir: 'ltr'|'rtl'}
     */
    private static function typed(string $text): array
    {
        $text = (string) preg_replace(['/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '/(?:(?!\s)\X){24}(?=\S)/u'], ['', "$0\u{200B}"], $text);

        return ['text' => $text, 'dir' => preg_match('/\p{L}/u', $text, $letter) === 1 && preg_match('/[\p{Arabic}\p{Hebrew}]/u', $letter[0]) === 1 ? 'rtl' : 'ltr'];
    }

    /**
     * How long the bar of each row is, in thousandths of the longest.
     *
     * @param  list<mixed>  $amounts
     * @return list<int>
     */
    private static function bars(array $amounts): array
    {
        $sizes = array_map(fn (mixed $amount): int => $amount instanceof Money ? max(0, $amount->amount) : 0, $amounts);
        $longest = max([1, ...$sizes]);

        return array_map(fn (int $size): int => (int) bcdiv(bcmul((string) $size, '1000', 0), (string) $longest, 0), $sizes);
    }
}
