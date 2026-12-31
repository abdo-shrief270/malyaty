<?php

namespace App\Modules\Assistant\Tools;

/** How Claude answers with figures: it reaches for this last, and nothing is read or changed. See Actions\AnswerMessage. */
final class ShowAnswer extends Tool
{
    public const string NAME = 'show_answer';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Shows your answer with a figure, a short list, or questions the user may tap next. Call it last, alone, once you know everything. Use only figures the tools gave you. For an answer that is only words, write it and do not call this.';
    }

    protected function permissions(): array
    {
        return ['assistant.view'];
    }

    protected function fields(): array
    {
        $amount = ['amount' => self::text('Such as "1980.00".'), 'currency' => self::text('ISO 4217 code.')];

        return [
            'say' => self::text('The answer in one or two short sentences, in the user\'s language.'),
            'title' => self::text('What the figure is, such as "Food, December".'),
            ...$amount,
            'rows' => ['type' => 'array', 'maxItems' => 8, 'description' => 'What it is made of, the largest first, or the things that were asked for.', 'items' => [
                'type' => 'object',
                'properties' => ['label' => ['type' => 'string'], 'detail' => self::text('A few words under it, such as "11 purchases" or a date.'), ...$amount],
                'required' => ['label', 'amount', 'currency'],
            ]],
            'suggestions' => ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string'], 'description' => 'Up to three short things the user may want to say next, in their words.'],
        ];
    }

    protected function required(): array
    {
        return ['say'];
    }
}
