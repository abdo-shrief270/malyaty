<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/** What is paid in parts. The app works out every payment from the terms: here only a price is divided, because Claude may not. */
final class SavePlan extends WriteTool
{
    private const array ICONS = ['loan' => 'landmark', 'installment' => 'hand-coins', 'card_installment' => 'credit-card', 'gameya' => 'users-round'];

    private const array NOTES = ['loan' => 'plan_loan', 'installment' => 'plan_parts', 'card_installment' => 'plan_card', 'gameya' => 'plan_gameya'];

    public function name(): string
    {
        return 'save_plan';
    }

    public function description(): string
    {
        return 'Prepares something with a fixed number of payments: a loan from a bank or a company, something bought in instalments, instalments on a credit card, also instead of a purchase that is recorded, or a gam\'eya (a savings circle). The app works out each payment. With `plan_id` a change of its terms, as long as nothing was recorded for it.';
    }

    protected function module(): string
    {
        return 'scheduled';
    }

    protected function permissions(): array
    {
        return ['scheduled.create', 'scheduled.update'];
    }

    protected function fields(): array
    {
        return [
            'plan_id' => self::text('The one to change, from `list_scheduled`. Leave it out for a new one.'),
            'kind' => self::choice(PlanCards::KINDS, '`installment` is paid to a shop or a school, `card_installment` is on a credit card.'),
            'title' => self::text('What it is, in a few words.'),
            'account_id' => self::text('Where it is paid from, or the credit card.'),
            'total' => self::amount('What was borrowed, or the whole price, which is divided over the payments.'),
            'amount' => self::amount('Each payment, when the user says that instead of `total`. Never for a `loan`.'),
            'payments' => ['type' => 'integer', 'description' => 'How many there are in all, with those that are paid already.'],
            'paid_before' => ['type' => 'integer', 'description' => 'How many of them were paid before. They are only counted.'],
            'next_on' => self::day('The day of the first payment, or of the next one when some are paid. Today or later.'),
            'frequency' => self::choice(['weekly', 'monthly', 'quarterly', 'yearly', 'custom'], '`monthly` when left out. `custom` is every `interval` days.'),
            'interval' => ['type' => 'integer', 'description' => '2 with `monthly` is every other month. 1 when left out.'],
            'annual_rate' => self::text('Only for a `loan`: the interest of a year in percent, such as "18.5". Ask for it. "0" only when there is none.'),
            'method' => self::choice(['reducing', 'flat'], 'What the interest is on: what is left, as with most banks and when left out, or the whole loan until the end.'),
            'turn' => ['type' => 'integer', 'description' => 'Only for a `gameya`, and needed there: which turn is the user\'s. The whole amount comes to them on that day.'],
            'bank_fee' => self::amount('Only for a `card_installment`: what the bank takes once for it, when the user says so.'),
            'purchase_id' => self::text('Only for a new `card_installment`: the purchase on the card it takes the place of, from `find_transactions`. Then without `total` and `amount`.'),
            'category_id' => self::text('A category for spending. Never for a `loan` or a `gameya`: the app has its own.'),
            'contact_id' => self::text('With whom.'),
            'records_itself' => self::flag('True when each payment should be recorded on its day without asking.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('plan_id');
        $before = $id === null ? null : $api->get("scheduled-items/{$id}")['data'];
        if ($before !== null && ($before['plan'] === null || $input->has('purchase_id'))) {
            throw Refusal::input($before['plan'] === null ? 'This is not paid in parts. Change it with `save_scheduled`.' : '`purchase_id` is only for a new one.');
        }
        $kind = $input->text('kind') ?? $before['kind'] ?? '';
        $account = $before === null || $input->has('account_id') ? $api->get('accounts/'.$input->id('account_id'))['data'] : null;
        $currency = $account['currency'] ?? $before['amount']['currency'];

        $purchase = $input->has('purchase_id') ? $api->get('transactions/'.$input->id('purchase_id'))['data'] : null;
        // What was put aside from it leaves the goal with it.
        $goals = $purchase === null ? [] : GoalCards::all($api);
        $bankCard = $kind === 'card_installment' ? BankCards::one($api, $account['id'] ?? $before['account']['id']) : null;

        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'scheduled-items' : "scheduled-items/{$id}", [
            'kind' => $kind,
            ...$input->only('title', 'account_id', 'category_id', 'contact_id'),
            ...self::terms($input, $kind, $currency, $before),
            ...($input->flag('records_itself') === null ? [] : ['posting_mode' => $input->flag('records_itself') === true ? 'auto' : 'confirm']),
            ...($purchase === null ? [] : ['purchase_id' => $purchase['id']]),
        ])['data'];

        $card = self::card($before, $after, $api);
        if ($purchase !== null) {
            $card->note('plan_for_purchase')->row('purchase_gone', TransactionCards::summary($purchase))->row('purchase_amount', $purchase['amount'], 'money')->row('purchase_date', $purchase['occurred_on'], 'date');
            GoalCards::changed($card, $goals, $api);
        }
        if ($bankCard !== null) {
            BankCards::changed($card, $bankCard, BankCards::one($api, $after['account']['id']));
        }

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed> the amounts and the days, as the API takes them. Of a change only what is said
     */
    private static function terms(ToolInput $input, string $kind, string $currency, ?array $before): array
    {
        $count = self::whole($input, 'payments') ?? $before['plan']['count'] ?? throw Refusal::input('`payments` is missing: how many there are in all. Ask when the user did not say.');
        $paidBefore = self::whole($input, 'paid_before') ?? $before['plan']['paid_before'] ?? 0;
        if ($paidBefore < 0 || $paidBefore >= $count) {
            throw Refusal::input('`paid_before` must be less than `payments`: at least one is still to come.');
        }
        $terms = [];
        if ($before === null || $input->only('payments', 'paid_before', 'next_on', 'frequency', 'interval') !== []) {
            $terms = ['paid_before' => $paidBefore, 'schedule' => [
                'frequency' => $input->text('frequency') ?? $before['schedule']['frequency'] ?? 'monthly',
                'interval' => self::whole($input, 'interval') ?? $before['schedule']['interval'] ?? 1,
                'starts_on' => $input->text('next_on') ?? $before['schedule']['starts_on'] ?? throw Refusal::input('`next_on` is missing: the day of the next payment.'),
                'total_occurrences' => $count - $paidBefore,
            ]];
        }

        if ($kind === 'loan') {
            return [...$terms, ...self::loan($input, $currency, $before)];
        }
        if ($input->has('annual_rate') || $input->has('method')) {
            throw Refusal::input('Only a `loan` has interest. For the others pass each payment as it is asked for, or the whole price.');
        }
        if (count($input->only('amount', 'total', 'purchase_id')) > 1) {
            throw Refusal::input('Pass only one of `amount`, `total` and `purchase_id`.');
        }
        if ($input->has('total')) {
            $total = $input->money('total', $currency)->toArray();
            $terms['amount'] = ['amount' => intdiv($total['amount'], $count), 'currency' => $currency];
        } elseif ($input->has('amount')) {
            $terms['amount'] = $input->money('amount', $currency);
        }

        return [...$terms,
            ...($input->has('turn') ? ['turn' => self::whole($input, 'turn')] : []),
            ...($input->has('bank_fee') ? ['fee' => $input->money('bank_fee', $currency)] : []),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>
     */
    private static function loan(ToolInput $input, string $currency, ?array $before): array
    {
        if ($input->has('amount')) {
            throw Refusal::input('The app works out each payment of a loan. Pass what was borrowed as `total`, with the interest.');
        }
        if ($before !== null && $input->only('total', 'annual_rate', 'method') === []) {
            return [];
        }
        $was = $before['plan']['loan'] ?? null;

        return ['loan' => [
            'principal' => $was !== null && ! $input->has('total') ? $was['principal'] : $input->money('total', $currency),
            'annual_rate' => rtrim($input->text('annual_rate') ?? $was['annual_rate'] ?? throw Refusal::input('`annual_rate` is missing. Ask the user how much interest the bank takes a year: it is in the contract.'), ' %'),
            'method' => $input->text('method') ?? $was['method'] ?? 'reducing',
        ]];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private static function card(?array $before, array $after, InnerApi $api): Card
    {
        $plan = $after['plan'];
        $was = $before['plan'] ?? null;
        $card = Card::of($before === null ? "plan_{$after['kind']}" : 'change_plan', $before === null ? self::ICONS[$after['kind']] : 'pencil')
            ->for($after['title'])->amount($plan['total'])->links('scheduled', $after['id']);
        if ($before === null) {
            $card->note(self::NOTES[$after['kind']]);
        } else {
            $card->change('total', $was['total'], $plan['total'], 'money');
        }
        $rhythm = fn (?array $item): ?array => $item === null ? null : [$item['schedule']['frequency'], $item['schedule']['interval']];
        $rate = fn (?array $one): ?string => isset($one['loan']) ? $one['loan']['annual_rate'].'%' : null;
        $method = fn (?array $one): ?string => ($one['loan']['annual_rate'] ?? '0') === '0' ? null : $one['loan']['method'] ?? null;
        $paid = fn (?array $one): ?string => ($one['paid_before'] ?? 0) === 0 ? null : (string) $one['paid_before'];
        $turn = fn (?array $one): ?string => isset($one['gameya']) ? "{$one['gameya']['turn']} / {$one['count']}" : null;
        [$costBefore, $cost] = [self::cost($before, $api), self::cost($after, $api)];
        $interest = fn (?array $one): ?array => ($one['total_interest']['amount'] ?? 0) === 0 ? null : $one['total_interest'] ?? null;
        $isIn = $after['direction'] === 'inflow';

        return $card->change('for', $before['title'] ?? null, $after['title'])
            ->change('each_payment', $before['amount'] ?? null, $after['amount'], 'money')
            ->change('payments', $was === null ? null : (string) $was['count'], (string) $plan['count'])
            ->change('paid_before', $paid($was), $paid($plan))
            ->change('often', $rhythm($before), $rhythm($after), 'rhythm')
            ->change($plan['paid_before'] === 0 ? 'first_payment' : 'next_payment', $before['schedule']['starts_on'] ?? null, $after['schedule']['starts_on'], 'date')
            ->change('last_payment', $before['schedule']['last_on'] ?? null, $after['schedule']['last_on'], 'date')
            ->change('yearly_interest', $rate($was), $rate($plan))
            ->change('interest_on', $method($was), $method($plan), 'choice')
            ->change('bank_fee', $was['fee'] ?? null, $plan['fee'], 'money')
            ->change($isIn ? 'to_get_in_all' : 'to_pay_in_all', $costBefore['total'] ?? null, $cost['total'] ?? null, 'money')
            ->change('of_it_interest', $interest($costBefore), $interest($cost), 'money')
            ->change('your_turn', $turn($was), $turn($plan))
            ->change('turn_on', $was['gameya']['turn_on'] ?? null, $plan['gameya']['turn_on'] ?? null, 'date')
            ->change($isIn ? 'into' : 'from', $before['account']['name'] ?? null, $after['account']['name'])
            ->change('category', $before['category']['name'] ?? null, $after['category']['name'] ?? null)
            ->change('contact', $before['contact']['name'] ?? null, $after['contact']['name'] ?? null)
            ->change('mode', $before['posting_mode'] ?? null, $after['posting_mode'], 'choice')
            ->change('visibility', $before['visibility'] ?? null, $after['visibility'], 'choice');
    }

    /**
     * What all payments of a loan that are still to come are together. Only the preview of the API says it.
     *
     * @param  array<string, mixed>|null  $item
     * @return array<string, mixed>|null null also for who may change one and not add any
     */
    private static function cost(?array $item, InnerApi $api): ?array
    {
        if (! isset($item['plan']['loan'])) {
            return null;
        }
        try {
            return $api->ask('POST', 'scheduled-items/preview', [
                'kind' => $item['kind'], 'direction' => $item['direction'], 'loan' => $item['plan']['loan'], 'paid_before' => $item['plan']['paid_before'],
                ...array_filter(array_intersect_key($item['schedule'], array_flip(['frequency', 'interval', 'starts_on', 'ends_on', 'total_occurrences'])), fn (mixed $value): bool => $value !== null),
            ])['data']['plan'];
        } catch (Refusal $e) {
            return $e->status === 403 ? null : throw $e;
        }
    }

    private static function whole(ToolInput $input, string $key): ?int
    {
        $number = filter_var($input->text($key) ?? 0, FILTER_VALIDATE_INT);

        return match (true) {
            ! $input->has($key) => null,
            $number === false => throw Refusal::input("`{$key}` must be a whole number."),
            default => $number,
        };
    }
}
