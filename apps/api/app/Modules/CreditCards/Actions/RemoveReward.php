<?php

namespace App\Modules\CreditCards\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Models\CardReward;
use App\Modules\CreditCards\Support\CardBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

final class RemoveReward
{
    public function __construct(private readonly WorkspaceContext $context, private readonly CardBook $book, private readonly ActivityLogger $activity) {}

    public function handle(Account $account, string $rewardId): void
    {
        DB::transaction(function () use ($account, $rewardId): void {
            $account = $this->book->hold($account->id, (string) $this->context->userId()) ?? throw (new ModelNotFoundException)->setModel(Account::class, [$account->id]);
            $reward = CardReward::query()->where('account_id', $account->id)->findOrFail($rewardId);
            $this->activity->record('credit_card.reward_removed', $account, $reward->only(['kind', 'value', 'earned_on']));
            $reward->delete();
        });
    }
}
