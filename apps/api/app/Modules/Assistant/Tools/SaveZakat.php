<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Zakat\Support\MemberTurn;

/** How the zakat of the user is worked out, and keeping that of a year, so that it can be paid. */
final class SaveZakat extends WriteTool
{
    public function name(): string
    {
        return 'save_zakat';
    }

    public function description(): string
    {
        return 'Prepares how the user\'s own zakat is worked out, or with `keep` keeps today\'s estimate as the zakat of the year, which has to be there before `pay_zakat`. Pass only what the user says. Never decide for them what counts.';
    }

    protected function module(): string
    {
        return 'zakat';
    }

    protected function permissions(): array
    {
        return ['zakat.create'];
    }

    protected function fields(): array
    {
        return [
            'keep' => self::flag('True to keep the zakat of this year as it is today. Done again, it takes the place of the one before while nothing of that is paid.'),
            'year_began_on' => self::day('The day their year began: when they first had the least amount, or paid zakat last. Empty to remove it.'),
            'calendar' => self::choice(['hijri', 'gregorian']),
            'nisab_basis' => self::choice(['gold', 'silver'], 'By which the least amount is worked out.'),
            'counts' => ['type' => 'array', 'maxItems' => 100, 'description' => 'Only what changes.', 'items' => ['type' => 'object', 'properties' => [
                'type' => self::choice(['account', 'holding', 'due', 'scheduled_item']),
                'id' => self::text('From `show_zakat` with `settings`.'),
                'counts' => self::flag('Whether it counts, or is taken off when it is owed.'),
            ]]],
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        // The choices are read and written as a whole. Nothing but their zakat is locked after this.
        app(MemberTurn::class)->take();
        $keeps = $input->flag('keep') === true;
        $fields = $input->only('calendar', 'nisab_basis');
        foreach ($input->only('year_began_on') as $day) {
            $fields['hawl_starts_on'] = $day;
        }
        $before = $api->get('zakat/profile')['data'];
        $wanted = $this->wanted($input, $before['choices']);
        if ($wanted !== []) {
            $fields['choices'] = self::choices($before['choices'], $wanted);
        }
        if ($fields === [] && ! $keeps) {
            throw Refusal::input('Pass what changes, or `keep`.');
        }

        $was = $keeps ? null : $api->get('zakat')['data'];
        $after = $fields === [] ? $before : $api->ask('PUT', 'zakat/profile', $fields)['data'];
        $known = $keeps ? ZakatCards::years($api) : [];
        $kept = $keeps ? $api->ask('POST', 'zakat/calculate')['data'] : null;
        $card = Card::of($keeps ? 'keep_zakat' : 'zakat_settings', ZakatCards::ICON)->note('zakat_estimate')->amount($kept['due'] ?? null)->links('zakat', $kept['id'] ?? null);
        $unchanged = $card->toArray();
        $card->change('nisab_basis', $before['nisab_basis'], $after['nisab_basis'], 'choice')
            ->change('zakat_calendar', $before['calendar'], $after['calendar'], 'choice')
            ->change('year_began_on', $before['hawl_starts_on'], $after['hawl_starts_on'], 'date');
        $counted = array_column($before['choices'], 'counts', 'id');
        foreach ($after['choices'] as $choice) {
            if (isset($counted[$choice['id']]) && $counted[$choice['id']] !== $choice['counts']) {
                $card->row($choice['counts'] ? 'counts' : 'counts_not', $choice['name']);
            }
        }
        if ($was !== null) {
            if ($card->toArray() === $unchanged) {
                throw Refusal::input('Nothing would change: it is like that already.');
            }

            $is = $api->get('zakat')['data'];

            return $card->change('zakat_now', $was['due'], $is['due'], 'money')->change('zakat_day', $was['due_on'], $is['due_on'], 'date')->row('visibility', 'private', 'choice');
        }
        $old = $known[$kept['id']] ?? null;

        return $card->row('zakat_day', $kept['due_on'], 'date', $old === null || $old['due_on'] === $kept['due_on'] ? null : $old['due_on'])
            ->row('zakatable', $kept['zakatable'], 'money')->row('nisab', $kept['nisab'], 'money')
            ->row('zakat_due', $kept['due'], 'money', $old['due'] ?? null)
            ->row('visibility', 'private', 'choice');
    }

    /**
     * @param  list<array<string, mixed>>  $known
     * @return array<string, bool> by id
     */
    private function wanted(ToolInput $input, array $known): array
    {
        $wanted = [];
        $types = array_column($known, 'type', 'id');
        foreach (is_array($input->values['counts'] ?? null) ? $input->values['counts'] : [] as $one) {
            $choice = new ToolInput(is_array($one) ? $one : []);
            $id = $choice->id('id');
            if (($types[$id] ?? null) !== $choice->text('type') || $choice->flag('counts') === null) {
                throw Refusal::input('Each of `counts` needs the `type` and `id` of one of the `choices` of `show_zakat` with `settings`, and `counts`.');
            }
            $wanted[$id] = $choice->flag('counts');
        }

        return $wanted;
    }

    /**
     * The API takes all choices at once: those that are not as they would be by themselves.
     *
     * @param  list<array<string, mixed>>  $known
     * @param  array<string, bool>  $wanted
     * @return list<array{type: string, id: string, counts: bool}>
     */
    private static function choices(array $known, array $wanted): array
    {
        $all = [];
        foreach ($known as $choice) {
            $counts = $wanted[$choice['id']] ?? $choice['counts'];
            if ($counts !== $choice['by_default']) {
                $all[] = ['type' => $choice['type'], 'id' => $choice['id'], 'counts' => $counts];
            }
        }

        return $all;
    }
}
