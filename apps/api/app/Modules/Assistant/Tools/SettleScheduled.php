<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SettleScheduled extends WriteTool
{
    public function name(): string
    {
        return 'settle_scheduled';
    }

    public function description(): string
    {
        return 'Prepares recording one day of something that repeats, when the user says that it was paid or arrived, or skipping it this time. With `plan_id` instead of a day: all that is left of a loan or of instalments is paid at once. The transaction is made with it: do not record another one.';
    }

    protected function module(): string
    {
        return 'scheduled';
    }

    protected function permissions(): array
    {
        return ['scheduled.update', 'scheduled.manage'];
    }

    protected function fields(): array
    {
        return [
            'day_id' => self::text('The day, from `list_scheduled` with `days`.'),
            'plan_id' => self::text('From `list_scheduled`, to pay all that is left of it now. Then no `day_id`.'),
            'skip' => self::flag('True when it does not happen this time.'),
            'amount' => self::amount('What really moved, when it was another amount than planned.'),
            'date' => self::day('When it really happened, when the user says so.'),
            'account_id' => self::text('Another account than planned, this time only.'),
            'attach_photo' => ReceiptPhoto::field(),
        ];
    }

    public function settle(array $input, string $today): array
    {
        return ($input['plan_id'] ?? '') === '' ? $input : ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        if ($input->has('plan_id')) {
            return $this->all($input, $api);
        }
        $path = 'scheduled-occurrences/'.$input->id('day_id');
        if ($input->flag('skip') === true) {
            $day = $api->ask('POST', $path.'/skip')['data'];

            $card = Card::of('skip_scheduled', 'skip-forward')->for($day['item']['title'])->amount($day['amount'])
                ->row('for', $day['item']['title'])->row('date', $day['due_on'], 'date');

            // Of what is paid in parts only a payment has a principal, and the turn of a gam'eya has none.
            return $day['principal'] === null ? $card : PlanCards::progress($card->note('payment_skipped'), null, $api->get("scheduled-items/{$day['item']['id']}")['data']);
        }

        $account = $input->has('account_id') ? $api->get('accounts/'.$input->id('account_id'))['data'] : null;
        $fields = $input->only('account_id');
        if ($input->has('date')) {
            $fields['occurred_on'] = $input->text('date');
        }
        if ($input->has('amount')) {
            // The API says so when it is not the currency of the account.
            $fields['amount'] = $input->money('amount', $account['currency'] ?? $this->currency($api, $input->id('day_id')));
        }
        $day = $api->ask('POST', $path.'/confirm', $fields)['data'];
        $isIn = $day['direction'] === 'inflow';
        $made = $day['transaction'];

        $card = Card::of($isIn ? 'scheduled_arrived' : 'scheduled_paid', $isIn ? 'arrow-down-left' : 'arrow-up-right')
            ->for($day['item']['title'])->amount($made['amount'] ?? $day['amount'], $isIn ? 1 : 0)
            ->row('for', $day['item']['title'])
            ->row($isIn ? 'into' : 'from', $account['name'] ?? $day['item']['account']['name'])
            ->row('date', $made['occurred_on'] ?? $day['due_on'], 'date')
            ->row('status', ($made['status'] ?? 'posted') === 'posted' ? null : $made['status'], 'choice')
            ->links('transaction', $made['id'] ?? null);
        if ($made !== null) {
            PlanCards::recorded($card, $api->get("scheduled-items/{$day['item']['id']}")['data'], $api->get("transactions/{$made['id']}")['data'], $day['principal']);
        }

        return ReceiptPhoto::attach($card, $input, $api, $made['id'] ?? null);
    }

    /** One transaction for all that is left. The first open payment takes it and the others fall away. */
    private function all(ToolInput $input, InnerApi $api): Card
    {
        if ($input->has('day_id') || $input->flag('skip') === true) {
            throw Refusal::input('Pass either `day_id`, or `plan_id` to pay all that is left. All of it cannot be skipped: `delete_record` takes it away.');
        }
        $id = $input->id('plan_id');
        $before = $api->get("scheduled-items/{$id}")['data'];
        $days = ['scheduled_item_id' => $id];
        $first = $api->get('scheduled-occurrences', ['limit' => 1, 'filter' => [...$days, 'status' => 'open']])['data'][0]['due_on'] ?? null;
        $after = $api->ask('POST', "scheduled-items/{$id}/early-settle", [
            ...$input->only('account_id'), 'occurred_on' => $input->text('date'),
            ...($input->has('amount') ? ['amount' => $input->money('amount', $before['amount']['currency'])] : []),
        ])['data'];
        $paid = $api->get('scheduled-occurrences', ['limit' => 1, 'filter' => [...$days, 'status' => 'posted', 'due_on' => ['from' => $first, 'to' => $first]]])['data'][0]['transaction']
            // Somebody paid that day at this very moment, in an account of their own.
            ?? throw new Refusal(409, ['code' => 'scheduled_item_changed', 'message' => __('scheduled::errors.scheduled_item_changed')]);
        $made = $api->get("transactions/{$paid['id']}")['data'];
        // Less than what is left pays all of it too: then the bank let the rest go.
        $principal = $made['amount']['amount'] < $before['plan']['left']['amount'] ? $made['amount'] : $before['plan']['left'];

        $isIn = $made['type'] === 'income';
        $card = Card::of($isIn ? 'rest_arrived' : 'rest_paid', $isIn ? 'arrow-down-left' : 'arrow-up-right')->for($after['title'])->amount($made['amount'], $isIn ? 1 : 0)
            ->row('for', $after['title'])
            ->row($isIn ? 'into' : 'from', $made['account']['name'])
            ->row('date', $made['occurred_on'], 'date')
            ->links('transaction', $made['id']);

        return ReceiptPhoto::attach(PlanCards::recorded($card, $after, $made, $principal, $before), $input, $api, $made['id']);
    }

    /** There is no route for one day. They come by day, so what the user means is near the front. */
    private function currency(InnerApi $api, string $id): string
    {
        foreach ($api->get('scheduled-occurrences', ['limit' => 100, 'filter' => ['status' => 'open']])['data'] as $day) {
            if ($day['id'] === $id) {
                return ($day['transaction']['amount'] ?? $day['amount'])['currency'];
            }
        }

        return $api->get('me/capabilities')['workspace']['base_currency'];
    }
}
