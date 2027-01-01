<?php

namespace App\Modules\Categories\Support;

/** What a category the app itself records in looks like when it is created. See SystemCategories. */
final readonly class SystemCategory
{
    /**
     * @param  string  $key  stable, at most 50 characters
     * @param  string  $kind  `income` or `expense`
     * @param  string  $name  a translation key; the category is named in the language of the workspace
     * @param  string|null  $parent  the key of another system category
     * @param  bool  $isCounted  false for money that only changes hands, such as money lent: it is neither income nor spending in any report
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $name,
        public string $icon,
        public string $color,
        public ?string $budgetGroup = null,
        public ?string $parent = null,
        public bool $isCounted = true,
    ) {}
}
