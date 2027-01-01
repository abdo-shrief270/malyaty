<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

/** What is owned besides money in accounts, what all of it comes to after what is owed, and the prices of gold and silver. */
final class ShowWorth extends ReadTool
{
    /** What says nothing about what it is worth. Whether it counts for zakat is shown only where the user asks about that. */
    private const array NOT_ASKED = ['is_zakatable' => true, 'can' => true];

    public function name(): string
    {
        return 'show_worth';
    }

    public function description(): string
    {
        return 'What the user owns besides money in accounts, their net worth, and what a gram of gold or silver costs. `holdings` are the things: gold, certificates, deposits, cars, homes and the rest, with what each is worth and why. `net_worth` is everything they own less what they owe today; with `months` also month by month. `prices` is the world price of a gram: a shop in Egypt asks more, so say that. The user can type the price they know in the app, on the page of what they own.';
    }

    protected function module(): string
    {
        return 'holdings';
    }

    protected function permissions(): array
    {
        return ['holdings.view'];
    }

    protected function fields(): array
    {
        return [
            'what' => self::choice(['holdings', 'net_worth', 'prices'], '`holdings` when left out.'),
            'holding_id' => self::text('Only this one, with the estimates there were of it.'),
            'include_ended' => self::flag('True for those that were sold or ended, in the place of the others.'),
            'months' => ['type' => 'integer', 'description' => 'For `net_worth`: how many months back, up to 60.'],
            'grams' => self::text('For `prices`: also what so many grams cost, such as "12.5".'),
            'on' => self::day('For `prices`: another day than today.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        return match ($input->text('what') ?? 'holdings') {
            'holdings' => $this->holdings($input, $api),
            'net_worth' => $this->netWorth($input, $api),
            'prices' => ['prices' => array_map(fn (array $price): array => [...$price, 'is_typed_in_this_workspace' => $price['source'] === 'own'], $api->get('metal-prices', $input->only('grams', 'on'))['data'])],
            default => throw Refusal::input('`what` is not one of these.'),
        };
    }

    /** @return array<string, mixed> */
    private function holdings(ToolInput $input, InnerApi $api): array
    {
        $id = $input->optionalId('holding_id');
        if ($id !== null) {
            return ['holding' => self::thing($api->get("holdings/{$id}")['data']), 'estimates' => $api->get("holdings/{$id}/valuations", ['limit' => 30])['data']];
        }
        $answer = $api->get('holdings', ['limit' => 40, ...$input->only('cursor'), 'filter' => ['is_archived' => $input->flag('include_ended') === true ? 'true' : 'false']]);

        return [...$answer, 'data' => array_map(self::thing(...), $answer['data'])];
    }

    /**
     * @param  array<string, mixed>  $holding
     * @return array<string, mixed> with how much more or less it is worth than what was paid, which Claude may not work out
     */
    private static function thing(array $holding): array
    {
        $worth = $holding['worth']['basis'] === 'purchase' ? null : $holding['worth']['amount'];
        $more = $worth === null || $holding['purchase_amount'] === null ? null : Money::fromArray($worth)->minus(Money::fromArray($holding['purchase_amount']));

        return [...array_diff_key($holding, self::NOT_ASKED), ...($more === null ? [] : [$more->isNegative() ? 'less_than_was_paid' : 'more_than_was_paid' => $more->absolute()->toArray()])];
    }

    /** @return array<string, mixed> */
    private function netWorth(ToolInput $input, InnerApi $api): array
    {
        $today = $api->get('net-worth')['data'];
        $today['owns'] = array_map(fn (array $line): array => [...$line, 'holding' => $line['holding'] === null ? null : ['id' => $line['holding']['id'], 'name' => $line['holding']['name']]], $today['owns']);
        $today['change_in_a_year'] = $today['change'];
        unset($today['change']);
        if (! $input->has('months')) {
            return $today;
        }
        $history = $api->get('net-worth/history', $input->only('months'));
        $points = $history['data'];
        $isWhole = $history['meta']['missing_currencies'] === [] && $history['meta']['without_price'] === [];

        return [...$today, 'by_month' => $points, 'left_out_of_some_months' => ['currencies' => $history['meta']['missing_currencies'], 'without_price' => $history['meta']['without_price']],
            // Only between days that are both whole it says something.
            ...(count($points) > 1 && $isWhole ? ['change_since_the_first_month' => Money::fromArray(array_last($points)['net'])->minus(Money::fromArray($points[0]['net']))->toArray()] : [])];
    }
}
