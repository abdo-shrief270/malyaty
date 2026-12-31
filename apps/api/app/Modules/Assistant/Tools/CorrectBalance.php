<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class CorrectBalance extends WriteTool
{
    public function name(): string
    {
        return 'correct_balance';
    }

    public function description(): string
    {
        return 'Prepares setting the balance of an account to what the user really has, when the app shows something else. The difference is recorded as a correction. Not for spending or income the user tells you about.';
    }

    protected function permissions(): array
    {
        return ['accounts.update'];
    }

    protected function fields(): array
    {
        return ['account_id' => self::text('From the context.'), 'balance' => self::amount('What is really in it today. Negative when money is owed, as on a credit card.')];
    }

    protected function required(): array
    {
        return ['account_id', 'balance'];
    }

    public function settle(array $input, string $today): array
    {
        return [...$input, 'date' => $today];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'accounts/'.$input->id('account_id');
        $account = $api->get($path)['data'];
        $real = $input->money('balance', $account['currency']);
        $shown = $api->get($path.'/balance', ['on' => $input->text('date')])['data']['balance'];
        if ($real->amount === $shown['amount']) {
            throw Refusal::input('Nothing would change: the app shows this balance already.');
        }
        $api->ask('POST', $path.'/reconcile', ['statement_balance' => $real, 'app_balance' => $shown, 'statement_on' => $input->text('date')]);

        return Card::of('correct_balance', 'scale')->for($account['name'])->amount($real->toArray())
            ->row('account', $account['name'])
            ->row('balance', $real->toArray(), 'money', $shown)
            ->row('date', $input->text('date'), 'date')
            ->links('account', $account['id']);
    }
}
