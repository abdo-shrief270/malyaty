<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class ChangeTransaction extends WriteTool
{
    public function name(): string
    {
        return 'change_transaction';
    }

    public function description(): string
    {
        return 'Prepares a correction of a transaction that is saved already. Pass only what changes. To correct a card that is not saved yet, call the tool that made it again with `replaces`.';
    }

    protected function permissions(): array
    {
        return ['transactions.update'];
    }

    protected function fields(): array
    {
        return [
            'transaction_id' => self::text('From `find_transactions`.'),
            'amount' => self::amount('The new amount, in the currency of its account.'),
            'description' => self::text('The new description. Empty to remove it.'),
            'category_id' => self::text('The new category.'),
            'contact_id' => self::text('The new contact. Empty to remove it.'),
            'account_id' => self::text('The account it belongs to instead. Not for a transfer.'),
            'date' => self::day('The new day.'),
            'project_id' => self::text('The project it was for, from `list_projects`. Empty to remove it.'),
            'cost_center_id' => self::text('The car or other thing it was for, from `assets` in the context or `list_assets`. Empty to remove it.'),
        ];
    }

    public function fieldsOfModules(): array
    {
        return ['project_id' => 'projects', 'cost_center_id' => 'cost_centers'];
    }

    protected function required(): array
    {
        return ['transaction_id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'transactions/'.$input->id('transaction_id');
        $before = $api->get($path)['data'];
        if (($before['in_use_by']['module'] ?? null) === 'shared_expenses' && ($input->has('amount') || $input->has('account_id') || $input->has('category_id'))) {
            throw Refusal::input('It is shared with others. The category of the user\'s part is changed with `split_expense`: `list_shared_expenses` finds the split with this `transaction_id`. Its amount and account stay until the split is removed.');
        }
        $changes = $input->only('description', 'contact_id', 'account_id');
        if ($input->has('date')) {
            $changes['occurred_on'] = $input->text('date');
        }
        if ($input->has('amount')) {
            $currency = $input->has('account_id') ? $api->get('accounts/'.$input->id('account_id'))['data']['currency'] : $before['amount']['currency'];
            $changes['amount'] = $input->money('amount', $currency);
        }
        $line = [...($input->has('category_id') ? ['category_id' => $input->id('category_id')] : []), ...$input->only('project_id', 'cost_center_id')];
        if ($line !== []) {
            if (count($before['lines']) > 1) {
                throw Refusal::input('It is split over several categories or projects. The user can change that on its own page in the app.');
            }
            $changes['lines'] = [['id' => $before['lines'][0]['id'] ?? null, ...$line, 'amount' => $changes['amount'] ?? $before['amount']]];
        }
        $zakat = $before['type'] === 'expense' ? ZakatCards::years($api) : [];
        $after = $api->ask('PATCH', $path, $changes)['data'];

        $card = Card::of("change_{$after['type']}", 'pencil')->for(TransactionCards::summary($after))->amount($after['amount'], $after['type'] === 'income' ? 1 : 0)
            ->change('amount', $before['amount'], $after['amount'], 'money')
            ->change('for', $before['description'], $after['description'])
            ->change('account', $before['account']['name'], $after['account']['name'])
            ->change('category', TransactionCards::categories($before), TransactionCards::categories($after))
            ->change('contact', $before['contact']['name'] ?? null, $after['contact']['name'] ?? null)
            ->change('date', $before['occurred_on'], $after['occurred_on'], 'date')
            // It follows the account, so another account can show it to everybody.
            ->change('visibility', $before['visibility'], $after['visibility'], 'choice')
            ->links('transaction', $after['id']);
        if (array_key_exists('project_id', $line)) {
            $card->change('project', TransactionCards::project($before, $api), TransactionCards::project($after, $api));
        }
        if (array_key_exists('cost_center_id', $line)) {
            $card->change('asset', AssetCards::of($before, $api), AssetCards::of($after, $api));
        }
        ZakatCards::changed($card, $zakat, $api);

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
