<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class SettleScheduled extends WriteTool
{
    public function name(): string
    {
        return 'settle_scheduled';
    }

    public function description(): string
    {
        return 'Prepares recording one day of something that repeats, when the user says that it was paid or arrived, or skipping it this time. The transaction is made with it: do not record another one.';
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
            'skip' => self::flag('True when it does not happen this time.'),
            'amount' => self::amount('What really moved, when it was another amount than planned.'),
            'date' => self::day('When it really happened, when the user says so.'),
            'account_id' => self::text('Another account than planned, this time only.'),
            'attach_photo' => ReceiptPhoto::field(),
        ];
    }

    protected function required(): array
    {
        return ['day_id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'scheduled-occurrences/'.$input->id('day_id');
        if ($input->flag('skip') === true) {
            $day = $api->ask('POST', $path.'/skip')['data'];

            return Card::of('skip_scheduled', 'skip-forward')->for($day['item']['title'])->amount($day['amount'])
                ->row('for', $day['item']['title'])->row('date', $day['due_on'], 'date');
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
        $isIn = $day['item']['direction'] === 'inflow';
        $made = $day['transaction'];

        $card = Card::of($isIn ? 'scheduled_arrived' : 'scheduled_paid', $isIn ? 'arrow-down-left' : 'arrow-up-right')
            ->for($day['item']['title'])->amount($made['amount'] ?? $day['amount'], $isIn ? 1 : 0)
            ->row('for', $day['item']['title'])
            ->row($isIn ? 'into' : 'from', $account['name'] ?? $day['item']['account']['name'])
            ->row('date', $made['occurred_on'] ?? $day['due_on'], 'date')
            ->row('status', ($made['status'] ?? 'posted') === 'posted' ? null : $made['status'], 'choice')
            ->links('transaction', $made['id'] ?? null);

        return ReceiptPhoto::attach($card, $input, $api, $made['id'] ?? null);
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
