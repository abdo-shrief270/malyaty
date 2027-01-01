<?php

namespace App\Modules\CreditCards\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Models\CardReward;
use App\Modules\CreditCards\Support\CardBook;
use App\Modules\CreditCards\Support\Refused;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Writes down what a card gave. It moves no money. */
final class AddReward
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates, private readonly CardBook $book, private readonly ActivityLogger $activity) {}

    /**
     * @param  array{kind: string, value: int, earned_on?: string, note?: string|null}  $data
     */
    public function handle(Account $account, array $data): CardReward
    {
        return DB::transaction(function () use ($account, $data): CardReward {
            $account = $this->book->hold($account->id, (string) $this->context->userId()) ?? throw (new ModelNotFoundException)->setModel(Account::class, [$account->id]);
            $data['earned_on'] ??= $this->rates->today();
            if ($data['earned_on'] > $this->rates->today()) {
                throw Refused::field('earned_on', 'not_yet');
            }
            $reward = CardReward::query()->create(['note' => null, ...$data, 'account_id' => $account->id, 'currency' => $account->currency]);
            $this->activity->record('credit_card.reward_added', $account, $reward->only(['kind', 'value', 'earned_on']));

            return $reward;
        });
    }
}
