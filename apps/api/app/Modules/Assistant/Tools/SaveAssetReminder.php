<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Assets;
use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveAssetReminder extends WriteTool
{
    public function name(): string
    {
        return 'save_asset_reminder';
    }

    public function description(): string
    {
        return 'Prepares something to remember about a car or another thing, such as the oil change, the licence or the insurance: by day, by odometer or both, whichever comes first. With `reminder_id` it changes one, says that it was `done`, or puts it off. It records no money: what it cost is a card of its own.';
    }

    protected function module(): string
    {
        return 'cost_centers';
    }

    protected function permissions(): array
    {
        return ['cost_centers.create', 'cost_centers.update'];
    }

    protected function fields(): array
    {
        $km = fn (string $description): array => ['type' => 'integer', 'description' => $description];

        return [
            'cost_center_id' => self::text('Which car or thing.'),
            'reminder_id' => self::text('The one that is there, from `reminders` of `list_assets` with `cost_center_id`. Leave it out for a new one.'),
            'title' => self::text('What to remember.'),
            'due_on' => self::day('The day. Empty to remove it.'),
            'due_at_km' => $km('What the odometer shows by then. 0 to remove it.'),
            'due_after_km' => $km('Instead of `due_at_km`, when the user says how far: the app adds it to the last odometer.'),
            'repeat_months' => $km('Then again every so many months, with a day. 12 for a year, 0 for only once.'),
            'repeat_km' => $km('Then again every so many km, with an odometer. 0 for only once.'),
            'amount' => self::amount('What it may cost, in the base currency, when the user says it. Empty to remove it.'),
            'done' => self::flag('True when it was done. One that repeats moves on to the next time by itself.'),
            'date' => self::day('With `done`: when it was done. Today when left out.'),
            'odometer' => $km('With `done`: what it showed then, when the user says it.'),
            'put_off_until' => self::day('The day to remind them again, when they want it later.'),
        ];
    }

    protected function required(): array
    {
        return ['cost_center_id'];
    }

    public function settle(array $input, string $today): array
    {
        return ($input['done'] ?? null) === true ? ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')] : $input;
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $asset = $api->get('cost-centers/'.$input->id('cost_center_id'))['data'];
        $path = "cost-centers/{$asset['id']}/reminders";
        $fields = self::fieldsFrom($input, $asset, $api);
        $isDone = $input->flag('done') === true;
        $isLater = $input->has('put_off_until');
        if (count(array_filter([$isDone, $isLater, $fields !== []])) !== 1) {
            throw Refusal::input('Change it, say that it was `done`, or put it off: one of them in each call. What to change is missing when none was passed.');
        }
        $id = $input->optionalId('reminder_id');
        if ($id === null) {
            return $isDone || $isLater ? throw Refusal::input('`reminder_id` is missing. `list_assets` with `cost_center_id` has the reminders.') : self::added($asset, $api->ask('POST', $path, $fields)['data']);
        }

        $before = Assets::reminders($asset['id'], $api)[$id] ?? throw Refusal::input('There is no such reminder for this one. `list_assets` with `cost_center_id` has them.');
        $after = $api->ask(...match (true) {
            $isDone => ['POST', "{$path}/{$id}/done", ['done_on' => $input->text('date'), ...$input->only('odometer')]],
            $isLater => ['POST', "{$path}/{$id}/snooze", ['until' => $input->text('put_off_until')]],
            default => ['PATCH', "{$path}/{$id}", $fields],
        })['data'];
        if ($after === $before) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }

        $card = Card::of($isDone ? 'reminder_done' : ($isLater ? 'reminder_later' : 'change_reminder'), 'bell')->for($after['title'])->links('cost_center', $asset['id'])->note('no_money')
            ->row('asset', $asset['name']);
        if ($isDone) {
            $card->row('date', $after['last_done_on'], 'date')->row('odometer', AssetCards::km($after['last_done_odometer']));
        }

        return AssetCards::state($card->change('what', $before['title'], $after['title'])
            ->change($isDone ? 'next_on' : 'remind_on', $before['due_on'], $after['due_on'], 'date')
            ->change($isDone ? 'next_at_km' : 'remind_at_km', AssetCards::km($before['due_odometer']), AssetCards::km($after['due_odometer']))
            ->change('often', self::months($before), self::months($after), 'rhythm')
            ->change('again_km', AssetCards::km($before['repeat_distance']), AssetCards::km($after['repeat_distance']))
            ->change('may_cost', $before['amount'], $after['amount'], 'money')
            ->change('put_off_until', $before['snoozed_until'], $after['snoozed_until'], 'date'), $before, $after);
    }

    /**
     * @param  array<string, mixed>  $asset
     * @return array<string, mixed> what to remember, as the API takes it
     */
    private static function fieldsFrom(ToolInput $input, array $asset, InnerApi $api): array
    {
        $fields = $input->only('title', 'due_on');
        foreach (['due_at_km' => 'due_odometer', 'repeat_months' => 'repeat_months', 'repeat_km' => 'repeat_distance'] as $key => $field) {
            if (isset($input->values[$key])) {
                $fields[$field] = $input->values[$key] === 0 ? null : $input->values[$key];
            }
        }
        if (isset($input->values['due_after_km'])) {
            if (! is_int($input->values['due_after_km']) || $input->values['due_after_km'] < 1 || isset($fields['due_odometer'])) {
                throw Refusal::input('`due_after_km` is a whole number above 0, and not together with `due_at_km`.');
            }
            $fields['due_odometer'] = $input->values['due_after_km'] + ($asset['odometer']['value'] ?? throw Refusal::input('No odometer is known for this one. Ask what it shows now and write that down with `log_asset` first, or ask at how many km it is due.'));
        }
        if (isset($input->values['amount'])) {
            $fields['amount'] = $input->has('amount') ? $input->money('amount', $api->get('me/capabilities')['workspace']['base_currency']) : null;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $asset
     * @param  array<string, mixed>  $made
     */
    private static function added(array $asset, array $made): Card
    {
        return Card::of('new_reminder', 'bell')->for($made['title'])->links('cost_center', $asset['id'])->note($made['due_on'] !== null && $made['due_odometer'] !== null ? 'reminder_first' : 'no_money')
            ->row('what', $made['title'])->row('asset', $asset['name'])
            ->row('remind_on', $made['due_on'], 'date')->row('remind_at_km', AssetCards::km($made['due_odometer']))
            ->row('often', self::months($made), 'rhythm')->row('again_km', AssetCards::km($made['repeat_distance']))
            ->row('may_cost', $made['amount'], 'money')
            ->row('reminder_state', $made['state'] === 'coming' ? null : $made['state'], 'choice')
            ->row('visibility', 'everyone', 'choice');
    }

    /**
     * @param  array<string, mixed>  $reminder
     * @return array{string, int}|null
     */
    private static function months(array $reminder): ?array
    {
        return $reminder['repeat_months'] === null ? null : ['monthly', $reminder['repeat_months']];
    }
}
