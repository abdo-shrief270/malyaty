<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class RecordTransaction extends WriteTool
{
    public function name(): string
    {
        return 'record_transaction';
    }

    public function description(): string
    {
        return 'Prepares one income or expense for the user to approve. Call it once for each. For a payment of something in `list_dues` use `settle_due`, and for money moved between the user\'s own accounts `record_transfer`.';
    }

    protected function permissions(): array
    {
        return ['transactions.create'];
    }

    protected function fields(): array
    {
        return [
            'type' => self::choice(['expense', 'income']),
            'account_id' => self::text('The account it was paid from or into. When the user does not say, take the one they usually use for this, or their only one, and say so in `say`.'),
            'amount' => self::amount('In the currency of the account, always positive.'),
            'description' => self::text('What it was, in a few of the user\'s own words.'),
            'category_id' => self::text('The category that fits best, of the same kind. Leave it out when none fits.'),
            'contact_id' => self::text('Whom it was paid to or came from, when they are a contact.'),
            'date' => self::day('The day it happened. Today when left out.'),
            'is_private' => self::flag('Only when the user asks to hide it from the other members, and only in a private account.'),
            'attach_photo' => ReceiptPhoto::field(),
            'project_id' => self::text('The project it was for, from `list_projects`, when the user names one.'),
            'cost_center_id' => self::text('The car, home or other thing it was for, such as a wash of the car, from `assets` in the context or `list_assets`. With litres or an odometer use `log_asset` instead.'),
        ];
    }

    public function fieldsOfModules(): array
    {
        return ['project_id' => 'projects', 'cost_center_id' => 'cost_centers'];
    }

    protected function required(): array
    {
        return ['type', 'account_id', 'amount'];
    }

    public function settle(array $input, string $today): array
    {
        return ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $account = $api->get('accounts/'.$input->id('account_id'))['data'];
        $line = $input->only('category_id', 'project_id', 'cost_center_id');
        $made = $api->ask('POST', 'transactions', [
            'type' => $input->text('type'),
            'account_id' => $account['id'],
            'amount' => $input->money('amount', $account['currency']),
            'occurred_on' => $input->text('date'),
            ...$input->only('description', 'contact_id'),
            ...($line === [] ? [] : ['lines' => [$line]]),
            ...($input->flag('is_private') === true ? ['visibility' => 'private'] : []),
        ])['data'];

        $card = TransactionCards::new($made)->row('project', TransactionCards::project($made, $api))->row('asset', AssetCards::of($made, $api));

        return ReceiptPhoto::attach($card, $input, $api, $made['id']);
    }
}
