<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

/** An expense that was paid for several people: a new one in one step, one that is recorded, or a change of its split. DeleteRecord removes one. */
final class SplitExpense extends WriteTool
{
    /** 100 percent, in hundredths. */
    private const int WHOLE = 10000;

    public function name(): string
    {
        return 'split_expense';
    }

    public function description(): string
    {
        return 'Prepares an expense the user paid for others too, so that each of them owes their part and only the user\'s own part counts as spending. For a new expense pass account and amount: this records it as well, so do not call `record_transaction` for it. For one that is recorded pass `transaction_id`. To change a split pass `shared_expense_id` and what changes.';
    }

    protected function module(): string
    {
        return 'shared_expenses';
    }

    protected function permissions(): array
    {
        return ['shared_expenses.create', 'shared_expenses.update'];
    }

    protected function fields(): array
    {
        return [
            'shared_expense_id' => self::text('The split to change, from `list_shared_expenses`.'),
            'transaction_id' => self::text('The recorded expense to split, from `find_transactions`.'),
            'account_id' => self::text('The account a new expense was paid from. When the user does not say, take the one they usually use, and say so in `say`.'),
            'amount' => self::amount('All that was paid for a new expense, in the currency of the account.'),
            'date' => self::day('The day of a new expense. Today when left out.'),
            'title' => self::text('What it was, in a few of the user\'s own words. The others\' parts are called like that too, where everybody in the workspace sees them, also when the account is private. A new one needs it, and so does a recorded one that is private.'),
            'category_id' => self::text('The category of the user\'s own part, of the kind `expense`. That of the recorded expense when left out.'),
            'split_method' => self::choice(['equal', 'exact', 'percent'], '`exact` with an amount for each share, `percent` with a percentage, never both. When left out it is what the shares have, and `equal` for a new one whose shares have neither: the app divides it.'),
            'shares' => ['type' => 'array', 'maxItems' => 50, 'description' => 'Everybody who shares it, with the user\'s own part as the one without `contact_id`. Leave that one out only when the user said that they pay no part themselves. Never divide: with `exact` and `percent` one share may go without its amount or percentage, and gets the rest. For a change these take the place of all shares, so name those that stay too.', 'items' => ['type' => 'object', 'properties' => [
                'contact_id' => self::text('From `list_contacts`. Prepare a new contact first when they are not there, and wait until it is saved. Leave it out for the user.'),
                'amount' => self::amount('Their part, with `exact`.'),
                'percent' => self::text('Their part with `percent`, such as "50" or "33.33".'),
            ]]],
            'group_label' => self::text('What several of them belong to, such as a trip, when the user names it. Empty to remove it.'),
            'due_on' => self::day('When the others should pay, when the user says it. Empty to remove it.'),
            'attach_photo' => ReceiptPhoto::field(),
        ];
    }

    public function settle(array $input, string $today): array
    {
        $fields = new ToolInput($input);

        return $fields->has('shared_expense_id') || $fields->has('transaction_id') || $fields->has('date') ? $input : [...$input, 'date' => $today];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('shared_expense_id');
        $fields = $input->only('title', 'category_id', 'group_label', 'due_on');
        if ($id !== null) {
            $before = $api->get("shared-expenses/{$id}")['data'];
            if ($input->has('shares') || $input->has('split_method')) {
                $fields += self::division($input, $before['split_method'], Money::fromArray($before['total']));
            }
            $after = $api->ask('PATCH', "shared-expenses/{$id}", $fields)['data'];
            $card = self::change($before, $after);
        } else {
            $recorded = $input->has('transaction_id') ? $api->get('transactions/'.$input->id('transaction_id'))['data'] : null;
            if ($recorded === null) {
                $account = $api->get('accounts/'.$input->id('account_id'))['data'];
                $total = $input->money('amount', $account['currency']);
                $fields += ['account_id' => $account['id'], 'amount' => $total, 'occurred_on' => $input->text('date')];
            } else {
                // What they owe is called like the title, and everybody sees that.
                if ($recorded['visibility'] === 'private' && $input->text('title') === null) {
                    throw Refusal::input('This expense is private, and everybody in the workspace sees the title of what is owed. Pass a `title` that the others may read. Ask the user when they did not say what to call it; do not take the description of the expense by yourself.');
                }
                $total = Money::fromArray($recorded['amount']);
                $fields += ['transaction_id' => $recorded['id'], 'title' => $recorded['description']];
            }
            $after = $api->ask('POST', 'shared-expenses', [...$fields, ...self::division($input, 'equal', $total)])['data'];
            $card = self::new($after, $recorded);
        }

        $transaction = $api->get('transactions/'.$after['transaction']['id'])['data'];
        $card->note('only_own_part')->links('shared_expense', $after['id'])
            // The expense is hidden with its account, what they owe is not.
            ->row('visibility', $transaction['visibility'] === 'private' ? 'owed_only' : null, 'choice');

        return ReceiptPhoto::attach($card, $input, $api, $transaction['id']);
    }

    /**
     * @param  array<string, mixed>  $split
     * @param  array<string, mixed>|null  $recorded  the expense as it was, when it was there
     */
    private static function new(array $split, ?array $recorded): Card
    {
        $category = $split['own_part']['amount'] > 0 ? $split['category']['name'] ?? null : null;
        $was = $recorded === null ? null : TransactionCards::categories($recorded);
        $card = Card::of('split_expense', 'split')->for($split['title'])->amount($split['total'])
            ->row('for', $split['title'])
            ->row('what', $split['transaction']['description'] === $split['title'] ? null : $split['transaction']['description'])
            ->row('from', $split['transaction']['account']['name'])
            ->row('category', $category, was: $category === null || $was === $category ? null : $was)
            ->row('date', $split['transaction']['occurred_on'], 'date')
            ->row('own_part', $split['own_part'], 'money');
        foreach (self::others($split) as $share) {
            $card->row('owes_you', $share['contact']['name'])->row('part', $share['amount'], 'money');
        }

        return $card->row('pay_back_on', $split['due_on'], 'date')->row('group', $split['group_label']);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function change(array $before, array $after): Card
    {
        $card = Card::of('change_split', 'pencil')->for($after['title'])->amount($after['total'])
            ->change('for', $before['title'], $after['title'])
            ->change('category', $before['category']['name'] ?? null, $after['category']['name'] ?? null)
            ->change('split_method', $before['split_method'], $after['split_method'], 'choice')
            ->change('own_part', $before['own_part'], $after['own_part'], 'money');
        $old = self::others($before);
        foreach (self::others($after) as $id => $share) {
            $was = $old[$id]['amount'] ?? null;
            unset($old[$id]);
            if ($was !== $share['amount']) {
                $card->row('owes_you', $share['contact']['name'])->row('part', $share['amount'], 'money', $was);
            }
        }
        foreach ($old as $share) {
            $card->row('owes_nothing', $share['contact']['name']);
        }
        $card->change('pay_back_on', $before['due_on'], $after['due_on'], 'date')->change('group', $before['group_label'], $after['group_label']);

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }

    /**
     * @param  array<string, mixed>  $split
     * @return array<string, array<string, mixed>> the shares of everybody but the user, by contact
     */
    public static function others(array $split): array
    {
        $shares = array_filter($split['shares'], fn (array $share): bool => $share['contact'] !== null);

        return array_combine(array_map(fn (array $share): string => $share['contact']['id'], $shares), $shares);
    }

    /**
     * The shares as the API takes them. It divides, checks the sum and says what is wrong; here only the share that was left
     * open gets what is left, because Claude may not work it out.
     *
     * @param  string  $method  when neither the input nor its shares say one
     * @return array{split_method: string, shares: list<array<string, mixed>>}
     */
    private static function division(ToolInput $input, string $method, Money $total): array
    {
        $wanted = is_array($input->values['shares'] ?? null) ? array_values($input->values['shares']) : [];
        if ($wanted === []) {
            throw Refusal::input('`shares` is missing: everybody who shares it, the user too.');
        }
        $shares = array_map(fn (mixed $values): ToolInput => new ToolInput(is_array($values) ? $values : []), $wanted);
        // Never equal parts for somebody who said an amount.
        $named = $input->text('split_method');
        $fields = ['exact' => 'amount', 'percent' => 'percent'];
        $passed = array_filter($fields, fn (string $field): bool => array_any($shares, fn (ToolInput $share): bool => $share->has($field)));
        if (count($passed) > 1) {
            throw Refusal::input('The shares have an `amount` and a `percent`: pass one of them for all shares, not both.');
        }
        $meant = array_key_first($passed);
        if ($named !== null && $meant !== null && $named !== $meant) {
            throw Refusal::input("`split_method` `{$named}` does not go with `{$passed[$meant]}` in the shares. Leave one of them out.");
        }
        $method = $named ?? $meant ?? $method;
        $field = $fields[$method] ?? null;
        $parts = array_map(fn (ToolInput $share): ?int => match (true) {
            $field === null || ! $share->has($field) => null,
            $field === 'amount' => $share->money('amount', $total->currency)->amount,
            default => self::hundredths((string) $share->text('percent')),
        }, $shares);

        $open = array_keys($parts, null, true);
        if ($field !== null && $open !== []) {
            $rest = ($field === 'amount' ? $total->amount : self::WHOLE) - array_sum($parts);
            if (count($open) > 1 || $rest < 0) {
                throw Refusal::input($rest < 0 ? 'The shares come to more than the whole.' : "Only one share can go without its `{$field}`. Ask the user for the others, or use `equal`.");
            }
            $parts[$open[0]] = $rest;
        }

        return ['split_method' => $method, 'shares' => array_map(fn (ToolInput $share, ?int $part): array => [
            'contact_id' => $share->optionalId('contact_id'),
            ...match ($field) {
                'amount' => ['amount' => Money::of((int) $part, $total->currency)],
                'percent' => ['percent' => sprintf('%d.%02d', intdiv((int) $part, 100), (int) $part % 100)],
                default => [],
            },
        ], $shares, $parts)];
    }

    private static function hundredths(string $percent): int
    {
        if (preg_match('/\A(\d{1,3})(?:\.(\d{1,2}))?\s?%?\z/', $percent, $found) !== 1) {
            throw Refusal::input('`percent` is a plain number up to 100 with at most two decimals, such as "33.33".');
        }

        return (int) $found[1] * 100 + (int) str_pad($found[2] ?? '', 2, '0');
    }
}
