<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Kernel\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What the member sees before they approve, made from what the API answered when it was tried, never from what Claude says.
 * It is stored without words of ours, which are put in when it is shown, in the language of that request.
 *
 *     Card::of('expense', 'arrow-up-right')->for('Internet')->amount($money)
 *         ->row('from', 'Cash')->day('date', '2026-12-31')->links('transaction', $id)
 */
final class Card
{
    /** @var array{title: string, icon: string, summary: string|null, amount: array{amount: int, currency: string}|null, sign: int, is_danger: bool, note: string|null, rows: list<array{label: string, type: string, value: mixed, was: mixed}>, link: array{type: string, id: string}|null} */
    private array $data;

    private function __construct(string $title, string $icon)
    {
        $this->data = ['title' => $title, 'icon' => $icon, 'summary' => null, 'amount' => null, 'sign' => 0, 'is_danger' => false, 'note' => null, 'rows' => [], 'link' => null];
    }

    /** What the tap does, a key of `verbs`, by the title. It saves something with any other. */
    private const array VERBS = [
        'remove_expense' => 'remove', 'remove_income' => 'remove', 'remove_transfer' => 'remove', 'skip_scheduled' => 'skip',
        'issue_invoice' => 'issue', 'send_invoice' => 'send', 'cancel_invoice' => 'cancel_invoice', 'feature_on' => 'switch_on', 'feature_off' => 'switch_off',
        'take_back' => 'remove',
        'cancel_loan' => 'cancel_loan', 'remove_split' => 'remove_split', 'cancel_split' => 'remove',
    ];

    /** @param  string  $title  a key of lang/<locale>/cards.php `titles`. Those with `delete_` say so on the button too */
    public static function of(string $title, string $icon): self
    {
        return new self($title, $icon);
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $card = new self('', '');
        // @phpstan-ignore assign.propertyType
        $card->data = $data;

        return $card;
    }

    /** What it is about, in a word or two: the line that stays when it is done. */
    public function for(?string $summary): self
    {
        $this->data['summary'] = $summary;

        return $this;
    }

    /**
     * @param  array{amount: int, currency: string}|null  $amount
     * @param  int  $sign  1 for money that comes in, which is shown with a plus
     */
    public function amount(?array $amount, int $sign = 0): self
    {
        $this->data['amount'] = $amount === null ? null : Money::fromArray($amount)->toArray();
        $this->data['sign'] = $sign;

        return $this;
    }

    /** It takes something away. */
    public function danger(?string $note = null): self
    {
        $this->data['is_danger'] = true;
        $this->data['note'] = $note;

        return $this;
    }

    /** @param  string  $note  a key of `notes`: what else follows from it */
    public function note(string $note): self
    {
        $this->data['note'] = $note;

        return $this;
    }

    public function links(string $type, mixed $id): self
    {
        $this->data['link'] = is_string($id) ? ['type' => $type, 'id' => $id] : null;

        return $this;
    }

    /**
     * A line of the card. One without a value is left out, and so is a change that changes nothing.
     *
     * @param  string  $label  a key of `labels`
     * @param  string  $type  `text`; `money` as { amount, currency }; `date` as Y-m-d; `feature`, a key of a module; `rhythm` as [frequency, interval]; `duration` in minutes; `month` as Y-m; or `choice` and `choices`, keys of `choices.<label>`
     * @param  mixed  $was  the value before
     */
    public function row(string $label, mixed $value, string $type = 'text', mixed $was = null): self
    {
        if (self::orNull($value) !== null || self::orNull($was) !== null) {
            $this->data['rows'][] = ['label' => $label, 'type' => $type, 'value' => self::orNull($value), 'was' => self::orNull($was)];
        }

        return $this;
    }

    private static function orNull(mixed $value): mixed
    {
        return in_array($value, ['', []], true) ? null : $value;
    }

    /** A line only when it is another value than before. */
    public function change(string $label, mixed $was, mixed $value, string $type = 'text'): self
    {
        return $was === $value ? $this : $this->row($label, $value, $type, $was);
    }

    public function hasRows(): bool
    {
        return $this->data['rows'] !== [];
    }

    /** Whether it says the same to the member. What was made has another id each time. */
    public function says(self $other): bool
    {
        $mine = $this->data;
        $theirs = $other->data;
        $mine['link'] = $theirs['link'] = null;

        // jsonb gives the keys back in another order.
        return $mine == $theirs;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * As a client shows it.
     *
     * @param  string  $status  of the action: a record that is only proposed cannot be opened
     * @return array<string, mixed>
     */
    public function render(string $status): array
    {
        $done = $status === ProposedAction::DONE;
        $title = $this->data['title'];
        $verb = self::VERBS[$title] ?? (str_starts_with($title, 'delete_') ? 'delete' : 'save');

        return [
            'title' => __('assistant::cards.titles.'.$title),
            'icon' => $this->data['icon'],
            'summary' => $this->data['summary'],
            'amount' => $this->data['amount'],
            'sign' => $this->data['sign'],
            'is_danger' => $this->data['is_danger'],
            'button' => __("assistant::cards.verbs.{$verb}.button"),
            'done' => __("assistant::cards.verbs.{$verb}.done"),
            'note' => $this->data['note'] === null ? null : __('assistant::cards.notes.'.$this->data['note']),
            'rows' => array_map(fn (array $row): array => [
                'label' => __('assistant::cards.labels.'.$row['label']),
                'type' => in_array($row['type'], ['choice', 'choices', 'rhythm', 'duration', 'month'], true) ? 'text' : $row['type'],
                'value' => self::words($row, $row['value']),
                'was' => self::words($row, $row['was']),
            ], $this->data['rows']),
            'link' => $done && ! $this->data['is_danger'] ? $this->data['link'] : null,
        ];
    }

    /** @param  array{label: string, type: string, value: mixed, was: mixed}  $row */
    private static function words(array $row, mixed $value): mixed
    {
        $word = fn (mixed $key): string => (string) __("assistant::cards.choices.{$row['label']}.".(is_scalar($key) ? $key : ''));

        return match (true) {
            $value === null => null,
            $row['type'] === 'choice' => $word($value),
            $row['type'] === 'choices' && is_array($value) => implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_map($word, $value)),
            $row['type'] === 'rhythm' && is_array($value) => trans_choice('assistant::cards.rhythm.'.$value[0], (int) $value[1]),
            $row['type'] === 'duration' && is_int($value) => self::duration($value),
            $row['type'] === 'month' && is_string($value) => CarbonImmutable::parse($value.'-01')->settings(['locale' => app()->getLocale()])->translatedFormat('F Y'),
            default => $value,
        };
    }

    /** "3 h 30 min", "3 h" or "45 min", as on the pages about time. */
    private static function duration(int $minutes): string
    {
        [$hours, $rest] = [intdiv($minutes, 60), $minutes % 60];

        return implode(' ', array_filter([
            $hours > 0 || $rest === 0 ? (string) __('assistant::cards.duration.hours', ['count' => $hours]) : null,
            $rest > 0 ? (string) __('assistant::cards.duration.minutes', ['count' => $rest]) : null,
        ]));
    }
}
