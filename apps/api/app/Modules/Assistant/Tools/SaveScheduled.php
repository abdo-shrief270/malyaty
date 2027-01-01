<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveScheduled extends WriteTool
{
    private const array SCHEDULE = ['frequency', 'interval', 'starts_on', 'ends_on', 'total_occurrences'];

    public function name(): string
    {
        return 'save_scheduled';
    }

    public function description(): string
    {
        return 'Prepares something that repeats, such as a salary, the rent, a subscription or a bill, or a change of one when `scheduled_id` is passed. With a fixed number of payments it is `save_plan`; of one of those this changes only the name, the account, the category, the contact, and whether it records itself or is paused. Use it when the user says that something happens every month or the like. A new one needs kind, title, amount, account, frequency and first day. What was paid already is a transaction of its own.';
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
            'scheduled_id' => self::text('The one to change, from `list_scheduled`. Leave it out for a new one.'),
            'kind' => self::choice(['salary', 'recurring_income', 'recurring_expense', 'subscription', 'variable_bill'], 'Money in: the first two. A `variable_bill` has another amount each time, and this one is a guess.'),
            'title' => self::text('What it is, in a few words.'),
            'amount' => self::amount('For each time, in the currency of the account.'),
            'account_id' => self::text('Where it is paid from or goes to.'),
            'category_id' => self::text('A category of the same kind, expense or income.'),
            'contact_id' => self::text('With whom. Empty to remove them.'),
            'frequency' => self::choice(['weekly', 'monthly', 'quarterly', 'yearly', 'custom'], '`custom` is every `interval` days.'),
            'interval' => ['type' => 'integer', 'description' => '2 with `monthly` is every other month. 1 when left out.'],
            'starts_on' => self::day('The first time, today or later. "On the 1st" is the next 1st.'),
            'ends_on' => self::day('The last day, when the user says that it ends.'),
            'total_occurrences' => ['type' => 'integer', 'description' => 'How many times in all, when the user says so. Not together with `ends_on`.'],
            'records_itself' => self::flag('True when it should be recorded on its day without asking. Otherwise the user confirms each time.'),
            'is_paused' => self::flag('True to pause it, false to go on. Only for one that is there, and then nothing else.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('scheduled_id');
        $before = $id === null ? null : $api->get("scheduled-items/{$id}")['data'];
        if ($id !== null && $before !== null && $input->flag('is_paused') !== null) {
            $after = $api->ask('POST', "scheduled-items/{$id}/".($input->flag('is_paused') === true ? 'pause' : 'resume'))['data'];

            $card = Card::of('change_scheduled', 'pencil')->for($after['title'])->amount($after['amount'], $after['direction'] === 'inflow' ? 1 : 0)->links('scheduled', $after['id'])
                ->row('for', $after['title'])->change('state', $before['status'], $after['status'], 'choice');

            return $after['plan'] !== null && $after['status'] === 'paused' ? $card->note('pause_keeps_debt') : $card;
        }
        if (isset($before['plan']) && $input->only('kind', 'amount', ...self::SCHEDULE) !== []) {
            throw Refusal::input('This is paid in parts, so its amounts and its days belong together. Change them with `save_plan`.');
        }

        $fields = $input->only('kind', 'title', 'account_id', 'category_id', 'contact_id');
        if ($input->has('amount')) {
            $currency = $before === null || $input->has('account_id') ? $api->get('accounts/'.$input->id('account_id'))['data']['currency'] : $before['amount']['currency'];
            $fields['amount'] = $input->money('amount', $currency);
        }
        if ($input->flag('records_itself') !== null) {
            $fields['posting_mode'] = $input->flag('records_itself') === true ? 'auto' : 'confirm';
        }
        $schedule = $input->only(...self::SCHEDULE);
        if ($schedule !== []) {
            $fields['schedule'] = $before === null ? $schedule : self::merge($before['schedule'], $schedule);
        }
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'scheduled-items' : "scheduled-items/{$id}", $fields)['data'];

        $isIn = $after['direction'] === 'inflow';
        $card = Card::of($id === null ? 'new_scheduled' : 'change_scheduled', $id === null ? 'calendar-clock' : 'pencil')->for($after['title'])->amount($after['amount'], $isIn ? 1 : 0)->links('scheduled', $after['id']);
        $rhythm = fn (?array $item): ?array => $item === null ? null : [$item['schedule']['frequency'], $item['schedule']['interval']];
        if ($before !== null) {
            $card->change('amount', $before['amount'], $after['amount'], 'money');
        }
        $card->change('for', $before['title'] ?? null, $after['title'])
            ->change('often', $rhythm($before), $rhythm($after), 'rhythm')
            ->change('starts_on', $before['schedule']['starts_on'] ?? null, $after['schedule']['starts_on'], 'date')
            ->change('last_on', $before['schedule']['last_on'] ?? null, $after['schedule']['last_on'], 'date')
            ->change($isIn ? 'into' : 'from', $before['account']['name'] ?? null, $after['account']['name'])
            ->change('category', $before['category']['name'] ?? null, $after['category']['name'] ?? null)
            ->change('contact', $before['contact']['name'] ?? null, $after['contact']['name'] ?? null)
            ->change('mode', $before['posting_mode'] ?? null, $after['posting_mode'], 'choice')
            // It follows the account. Of a new one only what is not the usual.
            ->change('visibility', $before['visibility'] ?? null, $before === null && $after['visibility'] !== 'private' ? null : $after['visibility'], 'choice');

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }

    /**
     * The API takes a schedule as a whole.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function merge(array $before, array $changes): array
    {
        $schedule = [...array_intersect_key($before, array_flip(self::SCHEDULE)), ...$changes];
        if (isset($changes['ends_on'])) {
            $schedule['total_occurrences'] = null;
        }
        if (isset($changes['total_occurrences'])) {
            $schedule['ends_on'] = null;
        }
        $isOtherRhythm = $schedule['frequency'] !== $before['frequency'] || $schedule['interval'] !== $before['interval'];
        if ($isOtherRhythm && ! isset($changes['starts_on'])) {
            $schedule['starts_on'] = $before['continues_on'] ?? $before['starts_on'];
        }

        return $schedule;
    }
}
