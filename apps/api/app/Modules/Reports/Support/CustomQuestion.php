<?php

namespace App\Modules\Reports\Support;

use App\Modules\Transactions\Models\Transaction;

/** What a member asks of the report they put together. The rules are in Files\CustomReportFile. */
final readonly class CustomQuestion
{
    public const string SPENDING = 'spending';

    public const string INCOME = 'income';

    /** Money in and out. */
    public const string FLOW = 'flow';

    public const array SHOWS = [self::SPENDING, self::INCOME, self::FLOW];

    /** What it can be narrowed down by, as the other reports. */
    public const array FILTERS = ['account_id', 'contact_id', 'tag_id', 'category_id'];

    /**
     * @param  string  $by  a key of ReportGroups
     * @param  array{account_id?: string, contact_id?: string, tag_id?: string, category_id?: string}  $ids
     */
    public function __construct(public string $show, public string $by, public Period $period, public array $ids = []) {}

    /**
     * @param  array<string, mixed>  $data  that has passed the rules, or what toArray() made
     */
    public static function from(array $data, Period $otherwise): self
    {
        $ids = [];
        foreach (self::FILTERS as $filter) {
            if (is_string($id = $data['filter'][$filter] ?? null)) {
                $ids[$filter] = strtolower($id);
            }
        }

        return new self($data['show'], $data['by'], isset($data['from'], $data['to']) ? new Period($data['from'], $data['to']) : $otherwise, $ids);
    }

    /** @return array{show: string, by: string, from: string, to: string, filter: array<string, string>} */
    public function toArray(): array
    {
        return ['show' => $this->show, 'by' => $this->by, ...$this->period->toArray(), 'filter' => $this->ids];
    }

    /** The type of the transactions it is about, null for both. */
    public function type(): ?string
    {
        return match ($this->show) {
            self::SPENDING => Transaction::EXPENSE,
            self::INCOME => Transaction::INCOME,
            default => null,
        };
    }
}
