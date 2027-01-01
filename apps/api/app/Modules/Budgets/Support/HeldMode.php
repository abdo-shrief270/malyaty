<?php

namespace App\Modules\Budgets\Support;

/** A budget mode, and the first month of the time without a break in which it holds. */
final readonly class HeldMode
{
    public const string NONE = 'none';

    public const string LIMITS = 'category_limit';

    public const string ENVELOPES = 'envelope';

    public const string PERCENTAGE = 'percentage';

    /**
     * @param  string|null  $since  Y-m. Null when there never was another than `none` before
     */
    public function __construct(public string $mode, public ?string $since) {}

    /**
     * The first month that counts for what is carried over into one of this time.
     *
     * @param  string  $month  Y-m, when something of its own begins
     */
    public function from(string $month): string
    {
        return max($month, $this->since ?? $month);
    }
}
