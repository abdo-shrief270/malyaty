<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\MonthBudgets;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class DeleteRecord extends WriteTool
{
    private const array PATHS = ['account' => 'accounts', 'category' => 'categories', 'contact' => 'contacts', 'due' => 'dues', 'scheduled' => 'scheduled-items',
        'project' => 'projects', 'invoice' => 'invoices', 'time_entry' => 'time-entries', 'loan' => 'loans', 'shared_expense' => 'shared-expenses',
        'budget' => 'budgets', 'goal' => 'goals', 'credit_card_reward' => 'accounts',
        'cost_center' => 'cost-centers', 'asset_log' => 'cost-centers', 'asset_reminder' => 'cost-centers', 'holding' => 'holdings', 'scenario' => 'scenarios'];

    public function name(): string
    {
        return 'delete_record';
    }

    public function description(): string
    {
        return 'Prepares deleting an account, a category, a contact, something owed, something that repeats, a project, an invoice that is still a draft or an entry of time, for good. Only for one made by mistake: what is in use cannot be deleted, and is put away with `is_archived` or `is_cancelled` instead, or a project with its `status`. Also takes away a limit of `list_budgets` or a goal. For a transaction use `remove_transaction`, for an issued invoice `cancel_invoice`. A `loan` is cancelled with the transaction that moved its money. A `shared_expense` is only the split: the expense stays, unless `with_expense` is true, and so it is for an `asset_log`, which is an entry of fuel or odometer. A `cost_center` is a car or other thing, and an `asset_reminder` what to remember about it.'
            .' A `holding` leaves the net worth of past days too: for one that was sold or ended use `save_holding` with `ended_on`. A `scenario` is one kept from `what_if`.';
    }

    protected function permissions(): array
    {
        return ['accounts.delete', 'categories.delete', 'contacts.delete', 'dues.delete', 'scheduled.delete', 'projects.delete', 'invoicing.delete', 'time_tracking.delete',
            'people_ledger.delete', 'shared_expenses.delete', 'budgets.delete', 'goals.delete', 'credit_cards.manage',
            'cost_centers.delete', 'holdings.delete', 'planning.delete'];
    }

    protected function fields(): array
    {
        return ['type' => self::choice(array_keys(self::PATHS)), 'id' => self::text('Its id.'),
            'with_expense' => self::flag('Only for a `shared_expense` or an `asset_log`: true to take back the expense too, when it was never paid.'),
            'account_id' => self::text('Only for a `credit_card_reward`, a note in `list_credit_cards`: its card.'),
            'cost_center_id' => self::text('Only for an `asset_log` or an `asset_reminder`, which need it: the car or thing it belongs to.')];
    }

    public function fieldsOfModules(): array
    {
        return ['cost_center_id' => 'cost_centers'];
    }

    protected function required(): array
    {
        return ['type', 'id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $type = $input->text('type') ?? '';
        if ($type === 'credit_card_reward') {
            return AddCreditCardReward::delete($input, $api);
        }
        if ($type === 'asset_log') {
            return AssetCards::deleteLog($input->id('cost_center_id'), $input->id('id'), $input->flag('with_expense') === true, $api);
        }
        if ($type === 'asset_reminder') {
            return AssetCards::deleteReminder($input->id('cost_center_id'), $input->id('id'), $api);
        }
        $path = (self::PATHS[$type] ?? throw Refusal::input('`type` is not one of these.')).'/'.$input->id('id');
        $record = $api->get($path)['data'];
        if ($type === 'loan') {
            return self::loan($record, $api);
        }
        if ($type === 'shared_expense') {
            return self::sharedExpense($record, $input->flag('with_expense') === true, $api);
        }
        if ($type === 'holding') {
            return self::holding($record, $api);
        }
        $isLoan = $type === 'due' && $record['kind'] === 'loan';
        if ($isLoan && $record['status'] !== 'cancelled' && self::hasMoney($record['id'], $api)) {
            throw Refusal::input('The money of this loan is recorded in an account, and would stay there. Use the type `loan`, which takes back both.');
        }
        // What is still to come of instalments is kept from the limit of their card.
        $bankCard = ($record['kind'] ?? null) === 'card_installment' ? BankCards::one($api, $record['account']['id']) : null;
        $holding = $type === 'scheduled' && $record['direction'] === 'inflow' ? HoldingCards::paying($record['id'], $api) : null;
        $api->ask('DELETE', $path);

        $card = Card::of("delete_{$type}", 'trash-2')->danger(match (true) {
            $type === 'scheduled' => 'recorded_stays',
            $isLoan => 'loan_gone',
            default => 'gone',
        })
            ->amount($record['amount'] ?? $record['total'] ?? $record['contract_amount'] ?? null, ($record['direction'] ?? null) === 'inflow' ? 1 : 0);
        if ($type === 'time_entry') {
            return $card->for($record['project']['name'])->row('project', $record['project']['name'])->row('time', $record['minutes'], 'duration')
                ->row('date', $record['worked_on'], 'date')->row('what', $record['note']);
        }
        if ($type === 'invoice') {
            return $card->for($record['contact']['name'])->row('contact', $record['contact']['name'])->row('invoice', $record['number'])->row('project', $record['project']['name'] ?? null)
                ->row('line', implode(' + ', array_column($record['items'], 'description')));
        }

        if ($type === 'budget') {
            $name = $record['category']['name'] ?? MonthBudgets::project($record, $api);

            return $card->note('limit_gone')->for($name)->row($record['scope_type'] === 'cost_center' ? 'asset' : ($record['category'] === null ? 'project' : 'category'), $name)->row('begins_on', $record['period'] === 'total' ? $record['starts_on'] : null, 'date')
                ->row('ends_on', $record['ends_on'], 'date');
        }
        if ($type === 'goal') {
            return $card->note('goal_gone')->for($record['name'])->row('name', $record['name'])->row('target', $record['target'], 'money')->row('saved', $record['saved'], 'money');
        }
        if ($type === 'scenario') {
            return ScenarioChanges::rows($card->note('scenario_gone')->for($record['name'])->row('name', $record['name']), null, $record);
        }

        if (isset($record['plan'])) {
            return PlanCards::deleted($card, $record, $api, $bankCard);
        }

        if ($type === 'scheduled' && $holding !== null) {
            $card->note('payouts_gone')->row('pays_out', $holding);
        }
        $card->for($record['name'] ?? $record['title'])
            ->row(isset($record['title']) ? 'for' : 'name', $record['name'] ?? $record['title'])
            ->row('contact', in_array($type, ['due', 'project'], true) ? $record['contact']['name'] : null);
        // One that anything else is on cannot be deleted, so these are only planned.
        foreach ($record['milestones'] ?? [] as $stage) {
            $card->note('project_gone')->row('stage', $stage['title'])->row('price', $stage['amount'], 'money');
        }

        return $card;
    }

    /** Whether a transaction moved the money of a loan and still counts. False too while loans are switched off and nobody can tell. */
    private static function hasMoney(string $id, InnerApi $api): bool
    {
        try {
            $transaction = $api->get("loans/{$id}")['data']['transaction'];
        } catch (Refusal $e) {
            return $e->isOutOfReach() ? false : throw $e;
        }

        return $transaction !== null && $transaction['status'] !== 'void';
    }

    /** @param  array<string, mixed>  $before */
    private static function loan(array $before, InnerApi $api): Card
    {
        // What was put aside from its money leaves the goal with it.
        $goals = ($before['transaction']['status'] ?? null) === 'posted' ? GoalCards::all($api) : [];
        $loan = $api->ask('POST', "loans/{$before['id']}/cancel")['data'];
        if ([$loan['due']['status'], $loan['transaction']['status'] ?? null] === [$before['due']['status'], $before['transaction']['status'] ?? null]) {
            throw Refusal::input('Nothing would change: it is cancelled already.');
        }
        $isLent = $loan['direction'] === 'lent';

        return GoalCards::changed(Card::of('cancel_loan', 'x')->for($loan['due']['contact']['name'])->amount($loan['transaction']['amount'] ?? $loan['due']['amount'])
            ->danger($loan['transaction'] === null ? 'loan_cancelled_before' : 'loan_cancelled')
            ->row($isLent ? 'to' : 'from', $loan['due']['contact']['name'])
            ->row($isLent ? 'from_account' : 'into_account', $loan['transaction']['account']['name'] ?? null)
            ->row('for', $loan['due']['title'])
            ->row('date', $loan['transaction']['occurred_on'] ?? null, 'date'), $goals, $api);
    }

    /** @param  array<string, mixed>  $split */
    private static function sharedExpense(array $split, bool $withExpense, InnerApi $api): Card
    {
        $goals = $withExpense ? GoalCards::all($api) : [];
        $api->ask('DELETE', "shared-expenses/{$split['id']}".($withExpense ? '?cancel_transaction=1' : ''));

        $card = Card::of($withExpense ? 'cancel_split' : 'remove_split', 'x')->for($split['title'])->amount($split['total'])->danger($withExpense ? 'split_cancelled' : 'split_removed')
            ->row('for', $split['title'])
            ->row('from', $split['transaction']['account']['name'])
            ->row('date', $split['transaction']['occurred_on'], 'date');
        if (! $withExpense) {
            $expense = $api->get("transactions/{$split['transaction']['id']}")['data'];
            $card->row('own_part', $expense['amount'], 'money', $split['own_part'])
                // Not when that one was archived meanwhile.
                ->change('category', $split['category']['name'] ?? null, TransactionCards::categories($expense));
        }
        foreach (SplitExpense::others($split) as $share) {
            $card->row('owes_nothing', $share['contact']['name']);
        }

        return GoalCards::changed($card, $goals, $api);
    }

    /** @param  array<string, mixed>  $holding */
    private static function holding(array $holding, InnerApi $api): Card
    {
        $plan = HoldingCards::plan($holding, $api);
        $api->ask('DELETE', "holdings/{$holding['id']}");

        return HoldingCards::changedPlan(Card::of('delete_holding', 'trash-2')->for($holding['name'])->amount($holding['worth']['amount'])
            ->danger(HoldingCards::isPlanned($holding) ? 'holding_gone_planned' : 'holding_gone')
            ->row('name', $holding['name'])->row('holding_type', $holding['type'], 'choice')
            ->row('pays_amount', $plan['item']['amount'] ?? null, 'money'), [$holding, $plan], [$holding, null]);
    }
}
