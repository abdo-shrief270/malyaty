<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/** The changes of a scenario: what Claude passes, what it reads and what stands on a card. */
final class ScenarioChanges
{
    /** Why one changes nothing, by what the API calls it. */
    private const array NO_EFFECT = [
        'item_missing' => 'What it changes is not there any more.',
        'day_passed' => 'Its day is over.',
        'rate_missing' => 'There is no exchange rate for its currency.',
        'not_counted' => 'It is in an account whose money does not count here, such as a credit card.',
    ];

    /**
     * As the API takes them.
     *
     * @return list<array<string, mixed>>
     *
     * @throws Refusal
     */
    public static function read(ToolInput $input, InnerApi $api): array
    {
        $given = $input->values['changes'] ?? null;
        if (! is_array($given) || $given === []) {
            throw Refusal::input('`changes` is missing: a list of what would be different, as in `what_if`.');
        }

        return array_map(function (mixed $values) use ($api): array {
            $one = new ToolInput(is_array($values) ? $values : []);
            $type = $one->text('type');
            $item = $type === 'change_item' ? $api->get('scheduled-items/'.$one->id('scheduled_id'))['data'] : null;
            $amount = $type === 'leave_out' ? null : $one->money('amount', $one->text('currency') ?? $item['amount']['currency'] ?? $api->get('me/capabilities')['workspace']['base_currency']);

            return match ($type) {
                'purchase' => ['type' => $type, 'title' => $one->text('title'), 'on' => $one->text('on'), 'amount' => $amount],
                'monthly' => ['type' => $type, 'title' => $one->text('title'), 'direction' => $one->text('direction') ?? 'out', 'on' => $one->text('on'), 'amount' => $amount],
                // A whole day says its month too.
                'change_item' => ['type' => $type, 'item_id' => $one->id('scheduled_id'), 'from' => mb_substr($one->text('from_month') ?? '', 0, 7), 'amount' => $amount],
                'leave_out' => ['type' => $type, 'item_id' => $one->id('scheduled_id')],
                default => throw Refusal::input('`type` of each change is `purchase`, `monthly`, `change_item` or `leave_out`.'),
            };
        }, array_values($given));
    }

    /**
     * The latest day on which one of them begins, to look far enough ahead. Null when all begin today.
     *
     * @param  list<array<string, mixed>>  $changes
     */
    public static function lastStart(array $changes): ?string
    {
        $days = array_filter(array_map(fn (array $one): ?string => $one['on'] ?? (isset($one['from']) ? $one['from'].'-01' : null), $changes));

        return $days === [] ? null : max($days);
    }

    /**
     * For Claude, in the words of the input.
     *
     * @param  list<array<string, mixed>>  $changes  as the API has them
     * @param  list<array{id: string, title: string}>  $items  those of them that the member sees
     * @param  list<array{index: int, reason: string}>  $ignored
     * @return list<array<string, mixed>>
     */
    public static function show(array $changes, array $items, array $ignored): array
    {
        $titles = array_column($items, 'title', 'id');
        $reasons = array_column($ignored, 'reason', 'index');

        return array_map(fn (array $one, int $index): array => [
            'type' => $one['type'], 'scheduled_id' => $one['item_id'] ?? null, 'title' => $one['title'] ?? $titles[$one['item_id'] ?? ''] ?? null, 'direction' => $one['direction'] ?? null,
            'amount' => $one['amount'] ?? null, 'on' => $one['on'] ?? null, 'from_month' => $one['from'] ?? null,
            ...(isset($reasons[$index]) ? ['changes_nothing' => self::NO_EFFECT[$reasons[$index]] ?? 'It has no effect.'] : []),
        ], $changes, array_keys($changes));
    }

    /**
     * Each change that is new, other than before or gone.
     *
     * @param  array<string, mixed>|null  $before  `Scenario` of the API
     * @param  array<string, mixed>|null  $after  null when all of it goes
     */
    public static function rows(Card $card, ?array $before, ?array $after): Card
    {
        $titles = array_column([...$before['items'] ?? [], ...$after['items'] ?? []], 'title', 'id');
        $old = $before['adjustments'] ?? [];
        $about = fn (array $one): array => [$one['type'], $one['item_id'] ?? null, $one['title'] ?? null, $one['direction'] ?? null];
        // Not as arrays, because jsonb gives the keys back in another order.
        $isSame = fn (array $one, array $other): bool => $about($one) === $about($other) && [$one['on'] ?? null, $one['from'] ?? null, $one['amount']['amount'] ?? null, $one['amount']['currency'] ?? null]
            === [$other['on'] ?? null, $other['from'] ?? null, $other['amount']['amount'] ?? null, $other['amount']['currency'] ?? null];
        foreach ($after['adjustments'] ?? [] as $one) {
            // The same again first, so that one of two with one name is not shown as the other.
            $at = array_find_key($old, fn (array $other): bool => $isSame($other, $one)) ?? array_find_key($old, fn (array $other): bool => $about($other) === $about($one));
            $was = $at === null ? null : $old[$at];
            if ($at !== null) {
                unset($old[$at]);
            }
            if ($was === null || ! $isSame($was, $one)) {
                self::row($card, $one, $titles)->change('amount', $was['amount'] ?? null, $one['amount'] ?? null, 'money')
                    ->change($one['type'] === 'monthly' ? 'starts_on' : 'date', $was['on'] ?? null, $one['on'] ?? null, 'date')
                    ->change('from_month', $was['from'] ?? null, $one['from'] ?? null, 'month');
            }
        }
        foreach ($old as $one) {
            self::row($card, $one, $titles, isGone: true);
        }

        return $card;
    }

    /**
     * @param  array<string, mixed>  $one
     * @param  array<string, string>  $titles
     */
    private static function row(Card $card, array $one, array $titles, bool $isGone = false): Card
    {
        $label = $one['type'] === 'monthly' ? "monthly_{$one['direction']}" : $one['type'];
        $title = $one['title'] ?? $titles[$one['item_id'] ?? ''] ?? null;
        [$value, $type] = $title === null ? ['unnamed', 'choice'] : [$title, 'text'];

        return $isGone ? $card->row($label, null, $type, $value) : $card->row($label, $value, $type);
    }
}
