<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListCreditCards extends ReadTool
{
    public function name(): string
    {
        return 'list_credit_cards';
    }

    public function description(): string
    {
        return 'The credit cards: what is to pay of the last statement (`to_pay`: all of it, the least, and by when), what is owed now (`used`), what the bank keeps of the limit for instalments (`kept`), what can still be used (`available`), the settings, and fees and interest the bank has probably taken that are not recorded (`suggestions`). With `account_id` also its last statements and rewards.';
    }

    protected function module(): string
    {
        return 'credit_cards';
    }

    protected function permissions(): array
    {
        return ['credit_cards.view'];
    }

    protected function fields(): array
    {
        return ['account_id' => self::text('Only this card.')];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $id = $input->optionalId('account_id');

        return ['data' => array_map(function (array $card) use ($id, $api): array {
            $account = $card['account'];
            unset($card['account']['last_four'], $card['to_pay']['statement_id']);
            $card['has_no_settings'] = $card['settings'] === null ? true : null;
            $card['suggestions'] = array_map(fn (array $one): array => ['kind' => $one['kind'], 'amount' => $one['amount']], $api->get("accounts/{$account['id']}/card/suggestions")['data']);
            if ($id !== null) {
                $card['statements'] = $api->get("accounts/{$id}/statements", ['limit' => 6])['data'];
                // Cashback comes as a bare number of minor units.
                $card['rewards'] = array_map(fn (array $one): array => $one['kind'] === 'points' ? $one : [...$one, 'value' => ['amount' => $one['value'], 'currency' => $account['currency']]],
                    $api->get("accounts/{$id}/rewards", ['limit' => 10])['data']);
            }

            return $card;
        }, $id === null ? $api->get('cards')['data'] : [$api->get("accounts/{$id}/card")['data']])];
    }
}
