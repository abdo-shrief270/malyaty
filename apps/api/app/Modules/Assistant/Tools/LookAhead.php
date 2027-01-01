<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

final class LookAhead extends ReadTool
{
    public function name(): string
    {
        return 'look_ahead';
    }

    public function description(): string
    {
        return 'What the user can still spend until their next income, and why: what is in the accounts, and what is taken off for bills, cards, dues and the rest. `income_not_confirmed` was due and is not counted until the user confirms it. With `months` or `on`, also how the balance goes on, with its lowest day. Only what is planned in the app is counted, not food and the like, unless `with_everyday_spending`. Credit cards and accounts with `include_in_safe_to_spend` false are left out. `what_counts` is changed with `change_settings`.';
    }

    protected function module(): string
    {
        return 'forecast';
    }

    protected function permissions(): array
    {
        return ['forecast.view'];
    }

    public function isOffered(WorkspaceContext $context, WorkspaceEntitlements $entitlements): bool
    {
        return parent::isOffered($context, $entitlements) && AheadView::mayRead($context);
    }

    protected function fields(): array
    {
        return [
            'wants_to_spend' => self::amount('What the user would like to spend now, in the base currency, to learn whether it fits.'),
            'months' => ['type' => 'integer', 'description' => 'How far the balance is followed, 1 to 12.'],
            'on' => self::day('The balance on this day, within a year.'),
            'with_everyday_spending' => self::flag('True to take off what they spend on an average day too.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $safe = $api->get('safe-to-spend')['data'];
        $settings = $api->get('forecast/settings')['data'];

        return [
            'can_spend' => [
                ...($safe['amount']['amount'] < 0 ? AheadView::shortBy($safe['amount']) : ['amount' => $safe['amount']]),
                'until' => $safe['until'], 'days' => $safe['days'], 'each_day' => $safe['per_day'],
                'in_accounts' => $safe['in_accounts'], 'taken_off' => $safe['goes_out'], 'taken_off_for' => $safe['groups'],
                'income_not_confirmed' => array_map(fn (array $one): array => ['on' => $one['planned_on'], ...AheadView::movement($one)], $safe['waiting_income']),
                'next' => array_map(fn (array $one): array => ['on' => $one['on'], ...AheadView::movement($one)], $safe['coming_up']),
                ...($input->has('wants_to_spend') ? ['after_spending_that' => self::after($input, $safe['amount'])] : []),
            ],
            'what_counts' => ['card_payment' => $settings['card_payment'], 'goals_count' => $settings['with_goals']],
            'currencies_left_out' => $safe['missing_currencies'],
            ...($input->has('months') || $input->has('on') || $input->has('with_everyday_spending') ? ['balance_ahead' => self::ahead($input, $api)] : []),
        ];
    }

    /**
     * @param  array{amount: int, currency: string}  $canSpend
     * @return array<string, mixed>
     */
    private static function after(ToolInput $input, array $canSpend): array
    {
        $left = Money::fromArray($canSpend)->minus($input->money('wants_to_spend', $canSpend['currency']))->toArray();

        return $left['amount'] < 0 ? AheadView::shortBy($left) : ['is_enough' => true, 'left' => $left];
    }

    /** @return array<string, mixed> */
    private static function ahead(ToolInput $input, InnerApi $api): array
    {
        $on = $input->text('on');
        $forecast = $api->get('forecast', ['months' => AheadView::months($input, $on), 'variable' => $input->flag('with_everyday_spending') === true ? 1 : 0])['data'];
        $balance = array_column($forecast['points'], 'balance', 'on')[$on ?? ''] ?? null;
        if ($on !== null && $balance === null) {
            throw Refusal::input('`on` is not a day from today on, as YYYY-MM-DD. For days that are over use `money_report`.');
        }

        return [
            'looks_until' => $forecast['to'],
            'lowest' => AheadView::lowest($forecast['lowest']),
            ...($balance === null ? [] : ['on_that_day' => ['on' => $on, 'balance' => $balance, ...AheadView::shortBy($balance)]]),
            'months' => array_map(fn (array $month): array => [
                'month' => $month['month'], 'money_in' => $month['money_in'], 'money_out' => $month['money_out'],
                ...($forecast['everyday'] === null ? [] : ['everyday_spending' => $month['everyday']]),
                'balance_at_its_end' => $month['balance'],
            ], $forecast['months']),
            'everyday_spending' => $forecast['everyday'],
        ];
    }
}
