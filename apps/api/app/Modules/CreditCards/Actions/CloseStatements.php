<?php

namespace App\Modules\CreditCards\Actions;

use App\Modules\CreditCards\Events\CardPaymentDue;
use App\Modules\CreditCards\Events\CardStatementClosed;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\CardBook;
use App\Modules\CreditCards\Support\CardDays;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Entitlements\ModuleGate;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The daily work for the bound workspace, from a job where nobody acts: closes the statements whose day has come, remembers the paid ones
 * and says what is to pay soon. Running it twice, or twice at once, closes and says nothing twice. One card that fails stops no other.
 */
final class CloseStatements
{
    /** So many days before the last day to pay. */
    private const int DAYS_BEFORE = 3;

    public function __construct(private readonly ModuleGate $modules, private readonly ExchangeRates $rates, private readonly CardBook $book) {}

    public function handle(): void
    {
        if (! $this->modules->enabled('credit_cards')) {
            return;
        }
        foreach (CreditCard::query()->orderBy('id')->pluck('account_id') as $accountId) {
            try {
                // Each on its own: a card is held only for as long as it takes.
                DB::transaction(fn () => $this->card($accountId));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function card(string $accountId): void
    {
        $account = $this->book->hold($accountId, null);
        $card = $account === null || $account->is_archived ? null : CreditCard::query()->where('account_id', $accountId)->first();
        if ($account === null || $card === null) {
            return;
        }
        $today = $this->rates->today();
        foreach ($this->book->close($card, $account) as $statement) {
            // Nobody wants to hear of those that were caught up on.
            if ($statement->due_on >= $today) {
                event(new CardStatementClosed($statement->workspace_id, $statement->id));
            }
        }
        foreach ($this->book->remember($account) as $state) {
            $statement = $state->statement;
            if ($state->left > 0 && $statement->due_announced_at === null && $statement->due_on >= $today && $statement->due_on <= CardDays::plus($today, self::DAYS_BEFORE)) {
                $statement->fill(['due_announced_at' => now()])->save();
                event(new CardPaymentDue($statement->workspace_id, $statement->id));
            }
        }
    }
}
