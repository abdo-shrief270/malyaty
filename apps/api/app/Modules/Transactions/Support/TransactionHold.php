<?php

namespace App\Modules\Transactions\Support;

/** Why a transaction stays as it is, said by a module that uses it. See TransactionHolds. */
final readonly class TransactionHold
{
    /** The description, the contact, the tags, and the categories, dimensions and notes of the lines. */
    public const string DETAILS = 'details';

    /** Everything else that PATCH changes: type, account, amounts, day, rate, the split. */
    public const string CHANGE = 'change';

    /** Submitting and posting. */
    public const string POST = 'post';

    public const string VOID = 'void';

    public const string DELETE = 'delete';

    /**
     * @param  string  $message  for people, in the language of the request: what uses it and what to do instead
     * @param  list<string>  $allows  the constants of what may still be done
     */
    public function __construct(public string $message, private array $allows = []) {}

    public function allows(string $what): bool
    {
        return in_array($what, $this->allows, true);
    }
}
