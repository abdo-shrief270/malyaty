<?php

namespace App\Modules\Reports\Support;

/**
 * What narrows a report down, besides its period. Ids that came from a client go through ResolveFilters first.
 */
final readonly class ReportFilters
{
    /**
     * @param  string|null  $type  Transaction::INCOME or ::EXPENSE, null for both
     * @param  list<string>|null  $categoryIds  a line is in one of them; null for all lines
     */
    public function __construct(
        public ?string $type = null,
        public ?string $accountId = null,
        public ?string $contactId = null,
        public ?string $tagId = null,
        public ?array $categoryIds = null,
    ) {}

    public function ofType(string $type): self
    {
        return new self($type, $this->accountId, $this->contactId, $this->tagId, $this->categoryIds);
    }
}
