<?php

namespace App\Modules\SharedExpenses\Http\Resources;

use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\SharedExpenses\Models\Share;
use App\Modules\SharedExpenses\Models\SharedExpense;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `SharedExpense` in the contract. Only for a member who sees its transaction.
 *
 * @mixin SharedExpense
 */
final class SharedExpenseResource extends JsonResource
{
    /**
     * What it shows, for `with()` and `load()`.
     *
     * @return array<int|string, mixed>
     */
    public static function relations(): array
    {
        return ['transaction.account', 'category', 'shares.contact', 'shares.due' => self::withWaiting(...)];
    }

    /**
     * @param  BelongsTo<Due, Share>  $due
     */
    private static function withWaiting(BelongsTo $due): void
    {
        $due->withWaiting();
    }

    public static function one(SharedExpense $split): self
    {
        return new self($split->load(self::relations()));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $split = $this->resource;
        $transaction = $split->transaction;
        $stillOwed = $split->stillOwed();
        $isPaid = $split->hasStandingPayments();

        return [
            'id' => $split->id,
            'title' => $split->title,
            'group_label' => $split->group_label,
            'split_method' => $split->split_method,
            'category' => $split->category?->only(['id', 'name', 'icon', 'color']),
            'due_on' => $split->due_on,
            'total' => $split->total(),
            'own_part' => $split->ownPart(),
            'others_part' => $split->total()->minus($split->ownPart()),
            'still_owed' => $stillOwed,
            'status' => $stillOwed->isZero() ? 'settled' : 'open',
            'transaction' => [
                'id' => $transaction->id,
                'account' => $transaction->account->only(['id', 'name', 'type']),
                'occurred_on' => $transaction->occurred_on,
                'description' => $transaction->description,
            ],
            'shares' => $split->shares->map(fn (Share $share): array => self::share($share, $split->total()->currency))->values()->all(),
            'created_at' => $split->created_at->toIso8601ZuluString(),
            'can' => [
                'update' => Gate::allows('update', $split),
                'delete' => ! $isPaid && Gate::allows('delete', $split),
                'cancel_transaction' => ! $isPaid && Gate::allows('cancel', $split),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function share(Share $share, string $currency): array
    {
        $due = $share->due;

        return [
            'contact' => $share->contact?->only(['id', 'name']),
            'amount' => Money::of($share->amount, $currency),
            'percent' => $share->percent === null ? null : sprintf('%d.%02d', intdiv($share->percent, 100), $share->percent % 100),
            'due' => $due === null ? null : [
                'id' => $due->id,
                'status' => $due->status,
                'settled' => $due->settled,
                'waiting' => $due->waiting(),
                'remaining' => $due->remaining(),
                'is_overdue' => $due->isOverdue(app(ExchangeRates::class)->today()),
            ],
        ];
    }
}
