<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/** Something that is owned: a new one, a change, a new estimate, or the end of it. DeleteRecord removes one that was a mistake. */
final class SaveHolding extends WriteTool
{
    public function name(): string
    {
        return 'save_holding';
    }

    public function description(): string
    {
        return 'Prepares something the user owns that is not money in an account, such as gold, a savings certificate, a car or a flat, or with `holding_id` a change, a new estimate (`worth`) or that it was sold or ended (`ended_on`). Gold needs grams and karat, and the app knows its price. A certificate or deposit needs `paid`. The others, silver too, need `worth`. No balance changes: when they bought or sold it just now, the money is a transaction of its own.';
    }

    protected function module(): string
    {
        return 'holdings';
    }

    protected function permissions(): array
    {
        return ['holdings.create', 'holdings.update'];
    }

    protected function fields(): array
    {
        return [
            'holding_id' => self::text('The one to change, from `show_worth`. Leave it out for a new one.'),
            'type' => self::choice(['gold', 'certificate', 'deposit', 'vehicle', 'property', 'equipment', 'other'], 'Only for a new one. Silver is `other`.'),
            'name' => self::text('A short name in the user\'s language.'),
            'is_private' => self::flag('True when only the user should see it. Otherwise everybody in the workspace does.'),
            'worth' => self::amount('What it is worth by the user\'s own estimate. Never yours, and not for gold.'),
            'worth_on' => self::day('The day of a new estimate. Today when left out.'),
            'grams' => self::text('The weight of gold, such as "12.5".'),
            'karat' => ['type' => 'integer', 'enum' => [18, 21, 22, 24], 'description' => 'Ask when the user does not say it.'],
            'paid' => self::amount('What was paid for it, or put into a certificate or deposit. Empty to remove it.'),
            'currency' => self::text('ISO 4217 code of the amounts of a new one. The base currency when left out.'),
            'bought_on' => self::day('Since when it is theirs, or the day a certificate began. Empty to remove it.'),
            'yearly_rate' => self::text('Of a certificate or deposit, in percent, such as "18".'),
            'pays' => self::choice(['monthly', 'quarterly', 'yearly', 'at_end'], 'How often a certificate or deposit pays. `at_end` needs `matures_on`.'),
            'pays_amount' => self::amount('What it pays each time, when the user says it. Otherwise the app works it out.'),
            'pays_into' => self::text('The account it pays into, in the same currency. One with `is_private` for a private certificate, and one without for a shared one. Each payout is then planned as income that the user confirms.'),
            'matures_on' => self::day('The last day of a certificate or deposit.'),
            'plan_payouts' => self::flag('False not to plan the payouts, true to plan them after all.'),
            'ended_on' => self::day('Since when it is not theirs any more, because it was sold, ended or is lost.'),
            'is_still_owned' => self::flag('True to count one again that had ended.'),
        ];
    }

    public function settle(array $input, string $today): array
    {
        $fields = new ToolInput($input);

        return $fields->has('holding_id') && $fields->has('worth') && ! $fields->has('worth_on') ? [...$input, 'worth_on' => $today] : $input;
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('holding_id');

        return $id === null ? $this->add($input, $api) : $this->change($api->get("holdings/{$id}")['data'], $input, $api);
    }

    private function add(ToolInput $input, InnerApi $api): Card
    {
        if ($input->has('worth_on') || $input->has('ended_on')) {
            throw Refusal::input('`worth_on` and `ended_on` are for one that is saved already. Prepare it first, with what it is worth today.');
        }
        $currency = $input->text('currency')
            ?? ($input->has('pays_into') ? $api->get('accounts/'.$input->id('pays_into'))['data']['currency'] : null)
            ?? $api->get('me/capabilities')['workspace']['base_currency'];
        $holding = $api->ask('POST', 'holdings', [...$this->given($input, $currency), ...$input->only('type'), ...($input->has('worth') ? ['worth' => $input->money('worth', $currency)] : [])])['data'];
        $plan = HoldingCards::plan($holding, $api);

        $card = Card::of('new_holding', HoldingCards::icon($holding))->for($holding['name'])->amount($holding['worth']['amount'])->links('holding', $holding['id'])
            ->note($holding['worth']['amount'] === null ? 'holding_no_price' : (HoldingCards::isPlanned($holding) ? 'holding_planned' : 'holding_only'))
            ->row('name', $holding['name'])->row('holding_type', $holding['type'], 'choice');
        self::describe($card, null, $holding);

        return $card->row('category', $plan['item']['category']['name'] ?? null)->row('visibility', $holding['visibility'] === 'private' ? 'private' : 'everyone', 'choice');
    }

    /** @param  array<string, mixed>  $before */
    private function change(array $before, ToolInput $input, InnerApi $api): Card
    {
        $path = "holdings/{$before['id']}";
        if ($input->has('type') || ($input->has('currency') && $input->text('currency') !== $before['currency'])) {
            throw Refusal::input('What it is and its currency stay. When that was a mistake, delete it and prepare a new one.');
        }
        $planned = HoldingCards::plan($before, $api);
        $fields = $this->given($input, $before['currency']);
        if ($input->has('ended_on')) {
            $fields += ['is_archived' => true, 'ended_on' => $input->text('ended_on')];
        } elseif ($input->flag('is_still_owned') === true) {
            $fields['is_archived'] = false;
        }
        if ($fields !== []) {
            $api->ask('PATCH', $path, $fields);
        }
        $replaced = null;
        if ($input->has('worth')) {
            $replaced = $this->estimateOn((string) $input->text('worth_on'), $path, $api);
            $api->ask('POST', $path.'/valuations', ['amount' => $input->money('worth', $before['currency']), 'valued_on' => $input->text('worth_on')]);
        }
        $after = $api->get($path)['data'];

        $hasEnded = $after['is_archived'] && ! $before['is_archived'];
        $card = Card::of($hasEnded ? 'holding_ended' : 'change_holding', $hasEnded ? HoldingCards::icon($after) : 'pencil')->for($after['name'])->amount($after['worth']['amount'])->links('holding', $after['id'])
            ->row('name', $after['name'], was: $before['name'] === $after['name'] ? null : $before['name']);
        $unchanged = $card->toArray();
        if ($input->has('worth')) {
            $card->row('estimate', $input->money('worth', $before['currency'])->toArray(), 'money', $replaced)->row('estimate_on', $input->text('worth_on'), 'date');
        }
        $card->change('worth_now', $before['worth']['amount'], $after['worth']['amount'], 'money');
        self::describe($card, $before, $after);
        $card->change('ended_on', $before['ended_on'], $after['ended_on'], 'date')
            ->change('visibility', $before['visibility'] === 'private' ? 'private' : 'everyone', $after['visibility'] === 'private' ? 'private' : 'everyone', 'choice');
        HoldingCards::changedPlan($card, [$before, $planned], [$after, HoldingCards::plan($after, $api)]);
        if ($card->toArray() === $unchanged && $before['name'] === $after['name']) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }

        return $hasEnded ? $card->note(HoldingCards::isPlanned($before) ? 'holding_ended_planned' : 'holding_ended') : $card->note('holding_only_changed');
    }

    /**
     * What is the same for a new one and a change, as the API takes it.
     *
     * @return array<string, mixed>
     */
    private function given(ToolInput $input, string $currency): array
    {
        $fields = $input->only('name', 'matures_on', 'plan_payouts');
        foreach ($input->only('bought_on', 'pays', 'pays_into') as $ours => $value) {
            $fields[['bought_on' => 'purchased_on', 'pays' => 'payout_frequency', 'pays_into' => 'payout_account_id'][$ours]] = $value;
        }
        if ($input->flag('is_private') !== null) {
            $fields['visibility'] = $input->flag('is_private') === true ? 'private' : 'workspace';
        }
        foreach (['grams' => 'grams', 'yearly_rate' => 'return_rate'] as $ours => $theirs) {
            if ($input->has($ours)) {
                $fields[$theirs] = trim((string) $input->text($ours), ' %');
            }
        }
        if ($input->has('karat')) {
            $fields['karat'] = (int) $input->text('karat');
        }
        foreach (['paid' => 'purchase_amount', 'pays_amount' => 'payout_amount'] as $ours => $theirs) {
            if ($input->has($ours)) {
                $fields[$theirs] = $input->money($ours, $currency);
            } elseif (($input->values[$ours] ?? null) === '') {
                $fields[$theirs] = null;
            }
        }

        return $fields;
    }

    /** @return array{amount: int, currency: string}|null the estimate that another one for this day takes the place of */
    private function estimateOn(string $day, string $path, InnerApi $api): ?array
    {
        $cursor = null;
        do {
            // The latest day first.
            $answer = $api->get($path.'/valuations', ['limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]);
            foreach ($answer['data'] as $one) {
                if ($one['valued_on'] <= $day) {
                    return $one['valued_on'] === $day ? $one['amount'] : null;
                }
            }
        } while (($cursor = $answer['meta']['next_cursor'] ?? null) !== null);

        return null;
    }

    /**
     * What it is, or only what is another than before.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private static function describe(Card $card, ?array $before, array $after): void
    {
        $isSavings = HoldingCards::isSavings($after);
        $percent = fn (?array $holding): ?string => isset($holding['return_rate']) ? $holding['return_rate'].'%' : null;
        $card->change('grams', $before['grams'] ?? null, $after['grams'])
            ->change('karat', self::asText($before['karat'] ?? null), self::asText($after['karat']))
            ->change('gram_price', $before['worth']['price_per_gram'] ?? null, $after['worth']['price_per_gram'], 'money')
            ->change($isSavings ? 'put_in' : 'paid_for_it', $before['purchase_amount'] ?? null, $after['purchase_amount'], 'money')
            ->change($isSavings ? 'began_on' : 'bought_on', $before['purchased_on'] ?? null, $after['purchased_on'], 'date')
            ->change('ends_on', $before['matures_on'] ?? null, $after['matures_on'], 'date')
            ->change('yearly_rate', $percent($before), $percent($after))
            ->change('pays', $before['payout']['frequency'] ?? null, $after['payout']['frequency'] ?? null, 'choice')
            ->change('pays_amount', $before['payout']['amount'] ?? null, $after['payout']['amount'] ?? null, 'money')
            ->change('into_account', $before['payout']['account']['name'] ?? null, $after['payout']['account']['name'] ?? null)
            ->change('pays_next', $before['payout']['next_on'] ?? null, $after['payout']['next_on'] ?? null, 'date')
            ->change('payout_plan', $before['payout']['status'] ?? null, $after['payout']['status'] ?? null, 'choice');
    }

    private static function asText(?int $number): ?string
    {
        return $number === null ? null : (string) $number;
    }
}
