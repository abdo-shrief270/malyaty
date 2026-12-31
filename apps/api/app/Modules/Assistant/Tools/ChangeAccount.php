<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class ChangeAccount extends WriteTool
{
    public function name(): string
    {
        return 'change_account';
    }

    public function description(): string
    {
        return 'Prepares a new name for an account, or puts it away (archives it) or brings it back. For a balance that is wrong use `correct_balance`.';
    }

    protected function permissions(): array
    {
        return ['accounts.update'];
    }

    protected function fields(): array
    {
        return [
            'account_id' => self::text('From the context.'),
            'name' => self::text('The new name.'),
            'institution' => self::text('The bank or company, never a number. Empty to remove it.'),
            'include_in_safe_to_spend' => self::flag('Whether its money counts as money to spend.'),
            'is_archived' => self::flag('True to put it away, false to bring it back.'),
        ];
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'accounts/'.$input->id('account_id');
        $before = $after = $api->get($path)['data'];
        $archive = $input->flag('is_archived');
        $changes = $input->only('name', 'institution', 'include_in_safe_to_spend');
        if ($archive === false && $before['is_archived']) {
            $changes['is_archived'] = false;
        }
        if ($changes !== []) {
            $after = $api->ask('PATCH', $path, $changes)['data'];
        }
        if ($archive === true && ! $before['is_archived']) {
            $after = $api->ask('POST', $path.'/archive')['data'];
        }

        $card = Card::of('change_account', 'pencil')->for($after['name'])->row('account', $after['name'], was: $before['name'] === $after['name'] ? null : $before['name']);
        $unchanged = $card->toArray();
        $card->change('institution', $before['institution'], $after['institution'])
            ->change('include_in_safe_to_spend', self::yes($before['include_in_safe_to_spend']), self::yes($after['include_in_safe_to_spend']), 'choice')
            ->change('archived', self::yes($before['is_archived']), self::yes($after['is_archived']), 'choice');
        if ($card->toArray() === $unchanged && $before['name'] === $after['name']) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }

        return $card->links('account', $after['id']);
    }

    private static function yes(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }
}
