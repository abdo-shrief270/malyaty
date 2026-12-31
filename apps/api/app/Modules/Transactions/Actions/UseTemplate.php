<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionTemplate;
use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Records what a template says, today unless the request says otherwise. Each field of the request takes the place of the
 * one in the template. The whole is then checked like any new transaction, because what the template names may be gone,
 * archived or hidden since it was saved.
 */
final class UseTemplate
{
    public function __construct(private readonly CreateTransaction $create, private readonly CreateTransfer $transfer) {}

    /**
     * @param  array<string, mixed>  $overrides  as the request sent them
     */
    public function handle(TransactionTemplate $template, array $overrides): Transaction
    {
        // Whoever names another type means something else than this template.
        Validator::make($overrides, ['type' => ['sometimes', Rule::in([$template->payload['type']])]])->validate();
        $input = [...$template->payload, ...$overrides];
        if (isset($overrides['amount']) && ! array_key_exists('received', $overrides) && $overrides['amount'] != ($template->payload['amount'] ?? null)) {
            // What arrives belongs to the amount of the template. Between two currencies it has to be said again.
            unset($input['received']);
        }
        $from = ['source' => Transaction::TEMPLATE, 'source_ref' => $template->id];

        return $input['type'] === Transaction::TRANSFER
            ? $this->transfer->handle([...EntryInput::newTransfer($input), ...$from])
            : $this->create->handle([...EntryInput::newEntry($input), ...$from]);
    }
}
