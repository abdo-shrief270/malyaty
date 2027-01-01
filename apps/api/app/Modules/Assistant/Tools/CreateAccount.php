<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class CreateAccount extends WriteTool
{
    public function name(): string
    {
        return 'create_account';
    }

    public function description(): string
    {
        return 'Prepares a new account: cash, a bank account, a phone wallet or a credit card.';
    }

    protected function permissions(): array
    {
        return ['accounts.create'];
    }

    protected function fields(): array
    {
        return [
            'type' => self::choice(['cash', 'bank', 'wallet', 'credit_card']),
            'name' => self::text('A short name in the user\'s language.'),
            'currency' => self::text('ISO 4217 code. The base currency when left out.'),
            'balance' => self::amount('What is in it now. For a credit card what is owed, as a negative number. Zero when left out.'),
            'institution' => self::text('The bank or company, never a number.'),
            'is_private' => self::flag('Only when the user asks to hide it from the other members.'),
        ];
    }

    protected function required(): array
    {
        return ['type', 'name'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        // One in another currency switches a module on, and so does a credit card.
        self::holdWorkspace();
        $currency = $input->text('currency') ?? $api->get('me/capabilities')['workspace']['base_currency'];
        $answer = $api->ask('POST', 'accounts', [
            ...$input->only('type', 'name', 'institution'),
            'currency' => $currency,
            ...($input->has('balance') ? ['opening_balance' => $input->money('balance', $currency)] : []),
            ...($input->flag('is_private') === true ? ['visibility' => 'private'] : []),
        ]);
        $account = $answer['data'];

        $card = Card::of('new_account', 'wallet')->for($account['name'])->amount($account['current_balance'])
            ->row('name', $account['name'])
            ->row('type', $account['type'], 'choice')
            ->row('institution', $account['institution'])
            ->row('visibility', $account['visibility'] === 'private' ? 'private' : null, 'choice')
            ->links('account', $account['id']);
        foreach ($answer['meta']['modules_enabled'] as $feature) {
            $card->row('also_on', $feature, 'feature');
        }

        return $card;
    }
}
