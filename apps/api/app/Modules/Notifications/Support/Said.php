<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Kernel\Money\Money;

/**
 * What a notification says to one member in the language of the moment. The amount stands alone and is in no text, because the
 * texts are shown on a locked phone and an app can hide amounts.
 */
final readonly class Said
{
    public const string NEUTRAL = 'neutral';

    /** Money came. */
    public const string POSITIVE = 'positive';

    /** Something is late or could not be done. */
    public const string ATTENTION = 'attention';

    /**
     * @param  string  $name  what it is about, alone: "Rent". For the lists in the summaries
     * @param  string  $icon  a name of the outline icon set
     * @param  array{kind: string, id: string}|null  $target  what opens
     * @param  string|null  $pushBody  the second line on a device, where "tap" would mean something else
     */
    public function __construct(
        public string $title,
        public string $name,
        public string $icon,
        public ?string $body = null,
        public ?Money $amount = null,
        public ?array $target = null,
        public string $tone = self::NEUTRAL,
        public ?string $pushBody = null,
    ) {}
}
