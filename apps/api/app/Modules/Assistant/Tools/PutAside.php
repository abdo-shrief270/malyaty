<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

/** What is put in a goal, and taken out of it again: its contributions in the API. */
final class PutAside extends WriteTool
{
    /** Of a hundred contributions each, to find the one that is taken out. */
    private const int PAGES = 10;

    public function name(): string
    {
        return 'put_aside';
    }

    public function description(): string
    {
        return 'Prepares noting that money was put aside for a goal. It moves no money, unless both accounts are passed: then it records the transfer between them too, so do not call `record_transfer` for it. With `contribution_id` it takes something out of the goal again, always the whole of it.';
    }

    protected function module(): string
    {
        return 'goals';
    }

    protected function permissions(): array
    {
        return ['goals.create', 'goals.manage'];
    }

    protected function fields(): array
    {
        return [
            'goal_id' => self::text('From `list_goals`.'),
            'amount' => self::amount('How much, in the currency of the goal. Needed unless something is taken out.'),
            'date' => self::day('The day. Today when left out.'),
            'note' => self::text('When the user says something about it.'),
            'transaction_id' => self::text('When the money moved already and that is recorded, such as a transfer to the savings: from `find_transactions`. Never the id of a card.'),
            'from_account_id' => self::text('When the user moves the money now: the account it leaves.'),
            'to_account_id' => self::text('And the one it goes to.'),
            'contribution_id' => self::text('To take out: from `list_goals` with `goal_id`.'),
        ];
    }

    protected function required(): array
    {
        return ['goal_id'];
    }

    public function settle(array $input, string $today): array
    {
        $input = array_filter($input, fn (mixed $value) => $value !== null && $value !== '');

        // What names a transaction has its day.
        return isset($input['transaction_id']) || isset($input['contribution_id']) ? $input : ['date' => $today, ...$input];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $goal = $api->get('goals/'.$input->id('goal_id'))['data'];
        if ($input->optionalId('contribution_id') !== null) {
            return $this->takeOut($goal, $input->id('contribution_id'), $api);
        }

        $amount = $input->money('amount', $goal['target']['currency']);
        $transfer = $this->transfer($input, $amount, $api);
        $transactionId = $transfer === null ? $input->optionalId('transaction_id') : $transfer['id'];
        $answer = $api->ask('POST', "goals/{$goal['id']}/contributions", ['amount' => $amount,
            ...($input->has('date') ? ['contributed_on' => $input->text('date')] : []),
            ...$input->only('note'), ...($transactionId === null ? [] : ['transaction_id' => $transactionId])]);
        $one = $answer['data'];

        $card = Card::of('put_aside', 'target')->for($goal['name'])->amount($one['amount'])->links('goal', $goal['id'])->note($transfer === null ? 'aside_only' : 'aside_moved')
            ->row('goal', $goal['name']);
        if ($transfer !== null) {
            [$from, $to] = TransactionCards::ends($transfer);
            $card->row('from', $from)->row('into', $to);
            $arrives = $transfer['counterpart']['amount'];
            $card->row('received', $arrives['currency'] === $transfer['amount']['currency'] ? null : $arrives, 'money');
        } elseif ($transactionId !== null) {
            $transaction = $api->get("transactions/{$transactionId}")['data'];
            $card->row('out_of', TransactionCards::summary($transaction))->row('recorded', $transaction['amount'], 'money');
        }
        $card->row('date', $one['contributed_on'], 'date')->row('note', $one['note']);

        return self::describe($card, $goal, $answer['meta']['goal']);
    }

    /** @return array<string, mixed>|null the transfer, when the money is moved with it */
    private function transfer(ToolInput $input, Money $amount, InnerApi $api): ?array
    {
        if (! $input->has('from_account_id') && ! $input->has('to_account_id')) {
            return null;
        }
        if ($input->has('transaction_id')) {
            throw Refusal::input('Pass the accounts only when the money still has to move, and not with a `transaction_id`.');
        }
        $from = $api->get('accounts/'.$input->id('from_account_id'))['data'];
        $to = $api->get('accounts/'.$input->id('to_account_id'))['data'];
        if (in_array('private', [$from['visibility'], $to['visibility']], true)) {
            throw Refusal::input('One of these accounts is private, and everybody sees what is put in a goal. Put the money aside without accounts, and record the transfer with `record_transfer`.');
        }
        if ($from['currency'] !== $amount->currency) {
            throw Refusal::input("The account it leaves is not in {$amount->currency}, as the goal is. Prepare the transfer with `record_transfer` first, and pass it as `transaction_id` once it is saved.");
        }

        return $api->ask('POST', 'transactions/transfer', ['from_account_id' => $from['id'], 'to_account_id' => $to['id'], 'amount' => $amount,
            'occurred_on' => $input->text('date'), ...($input->has('note') ? ['description' => $input->text('note')] : [])])['data'];
    }

    /** @param  array<string, mixed>  $goal */
    private function takeOut(array $goal, string $id, InnerApi $api): Card
    {
        $one = $this->contribution($goal, $id, $api);
        $api->ask('DELETE', "goals/{$goal['id']}/contributions/{$id}");

        return self::describe(Card::of('take_back', 'trash-2')->danger('taken_out')->for($goal['name'])->amount($one['amount'])->links('goal', $goal['id'])
            ->row('goal', $goal['name'])->row('date', $one['contributed_on'], 'date')->row('note', $one['note']), $goal, $api->get("goals/{$goal['id']}")['data']);
    }

    /**
     * @param  array<string, mixed>  $goal
     * @return array<string, mixed>
     */
    private function contribution(array $goal, string $id, InnerApi $api): array
    {
        $cursor = null;
        for ($page = 0; $page < self::PAGES; $page++) {
            $answer = $api->get("goals/{$goal['id']}/contributions", ['limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]);
            $found = array_find($answer['data'], fn (array $one) => $one['id'] === $id);
            if ($found !== null) {
                return $found;
            }
            if (($cursor = $answer['meta']['next_cursor'] ?? null) === null) {
                break;
            }
        }

        throw Refusal::input('`contribution_id` is not one of this goal. Take it from `list_goals` with `goal_id`.');
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function describe(Card $card, array $before, array $after): Card
    {
        return $card->change('saved', $before['saved'], $after['saved'], 'money')->row('missing', $after['missing']['amount'] === 0 ? null : $after['missing'], 'money')
            ->change('goal_status', $before['status'], $after['status'], 'choice');
    }
}
