<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Kernel\Money\Money;

/** Something that is owed, `OwedLine` in the contract. */
final readonly class OwedLine
{
    public const string ACCOUNT = 'account';

    public const string DUE = 'due';

    /** The smaller dues together. */
    public const string MORE = 'more';

    public function __construct(
        public string $kind,
        public Money $amount,
        public ?string $id = null,
        public ?string $name = null,
        public ?string $person = null,
        public ?string $accountType = null,
        public ?string $dueOn = null,
        public ?int $paymentsLeft = null,
        public int $count = 1,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind, 'id' => $this->id, 'name' => $this->name, 'person' => $this->person, 'account_type' => $this->accountType,
            'due_on' => $this->dueOn, 'payments_left' => $this->paymentsLeft, 'count' => $this->count, 'amount' => $this->amount,
        ];
    }
}
