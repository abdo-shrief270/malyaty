<?php

namespace App\Modules\AccountData\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Models\Reconciliation;
use App\Modules\Assistant\Models\Insight;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\FileName;
use App\Modules\Attachments\Support\FileType;
use App\Modules\Auth\Models\User;
use App\Modules\Branches\Models\Branch;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\EnvelopeAllocation;
use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CreditCards\Models\CardReward;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\CardLedger;
use App\Modules\CreditCards\Support\StatementState;
use App\Modules\Currency\Models\Currency;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Departments\Models\Department;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceItem;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Invoicing\Support\Parties;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Planning\Models\Scenario;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\SharedExpenses\Models\Share;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Models\ZakatProfile;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The part of one workspace that goes into a user's copy. It runs with the workspace bound and the member acting, reads
 * through the same scopes and policies as the screens (CLAUDE.md rule 2), and leaves out what the member's role does not
 * show them.
 *
 * In a workspace they own that is everything they see there. In one of somebody else it is what they recorded themselves:
 * a member is not handed the books of a company because they work with them.
 */
final class WorkspaceExport
{
    /** @var array<string, int>|null */
    private ?array $minorUnits = null;

    public function __construct(private readonly WorkspaceContext $context, private readonly Gate $gate) {}

    /**
     * @param  bool  $isOwner  whether the workspace is theirs
     * @param  string  $folder  an empty folder on this machine
     */
    public function write(User $user, bool $isOwner, string $folder): void
    {
        $own = function (Builder $query, string $column = 'created_by') use ($user, $isOwner): Builder {
            return $isOwner ? $query : $query->where($query->getModel()->qualifyColumn($column), $user->id);
        };

        if ($this->context->can('accounts.view')) {
            $this->accounts($user, $own, $folder);
            $this->reconciliations($user, $own, $folder);
        }
        if ($this->context->can('categories.view')) {
            $this->categories($own, $folder);
        }
        if ($this->context->can('contacts.view')) {
            $this->contacts($own, $folder);
            $this->dues($own, $folder);
            $this->payments($user, $own, $folder);
        }
        if ($this->context->can('transactions.view')) {
            $this->transactions($user, $own, $folder);
        }
        if ($this->context->can('shared_expenses.view') && $this->context->can('transactions.view') && $this->context->can('dues.view')) {
            $this->sharedExpenses($user, $own, $folder);
        }
        if ($this->context->can('projects.view')) {
            $this->projects($own, $folder);
        }
        if ($this->context->can('invoicing.view')) {
            $this->invoices($own, $isOwner, $folder);
        }
        if ($this->context->can('time_tracking.view')) {
            $this->time($own, $folder);
        }
        if ($this->context->can('attachments.view')) {
            $this->files($user, $own, $folder);
        }
        if ($this->context->can('scheduled.view')) {
            $this->scheduled($user, $own, $folder);
        }
        if ($this->context->can('budgets.view')) {
            $this->budgets($own, $isOwner, $folder);
        }
        if ($this->context->can('goals.view')) {
            $this->goals($user, $own, $folder);
        }
        if ($this->context->can('credit_cards.view')) {
            $this->cards($user, $own, $folder);
        }
        if ($this->context->can('holdings.view')) {
            $this->holdings($user, $own, $isOwner, $folder);
        }
        if ($this->context->can('zakat.view')) {
            $this->zakat($user, $folder);
        }
        if ($this->context->can('cost_centers.view')) {
            $this->costCenters($user, $own, $folder);
        }
        $this->branchesAndDepartments($own, $folder);
        if ($this->context->can('planning.view')) {
            $this->scenarios($user, $folder);
        }
        $this->chats($user, $folder);
        $this->insights($user, $folder);
        $this->notificationPreferences($user, $folder);
    }

    /** What they chose to be told about here. What they never changed has the default and is not in it. */
    private function notificationPreferences(User $user, string $folder): void
    {
        $chosen = NotificationPreference::query()->where('user_id', $user->id)->orderBy('event_key')->get()
            ->filter(fn (NotificationPreference $row): bool => $row->channels !== [] || $row->days_before !== null);
        if ($chosen->isEmpty()) {
            return;
        }
        $csv = $this->csv($folder, 'notification_preferences', ['kind', 'push', 'email_channel', 'days_before']);
        foreach ($chosen as $row) {
            $csv->add([$row->event_key, $row->channels['push'] ?? null, $row->channels['email'] ?? null, $row->days_before]);
        }
        $csv->close();
    }

    /**
     * What was planned, with a row for each amount a budget had. Envelopes and the parts of the income belong to nobody, so they are
     * only in the copy of the owner.
     *
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function budgets(\Closure $own, bool $isOwner, string $folder): void
    {
        $csv = $this->csv($folder, 'budgets', ['id', 'kind', 'name', 'period', 'counts_from', 'currency', 'amount', 'percent', 'rollover', 'starts_on', 'ends_on']);
        // Deleted ones have no budget.
        $names = [...Project::query()->pluck('name', 'id')->all(), ...CostCenter::query()->pluck('name', 'id')->all()];
        /** @var Budget $budget */
        foreach ($own(Budget::query()->with(['amounts', 'category']))->lazyById(500) as $budget) {
            $name = $budget->scope_key ?? ($budget->isOfCategory() ? $budget->category?->name : $names[(string) $budget->scope_id] ?? $budget->scope_id);
            $row = fn (string $from, ?string $amount): array => [
                $budget->id, $budget->scope_type, $name, $budget->period, $from, $budget->currency, $amount, $budget->percent, $budget->rollover, $budget->starts_on, $budget->ends_on,
            ];
            if ($budget->scope_type === Budget::GROUP) {
                $csv->add($row($budget->starts_on, null));
            }
            foreach ($budget->amounts as $amount) {
                $csv->add($row($amount->starts_on, $this->amount($amount->amount, (string) $budget->currency)));
            }
        }
        $csv->close();
        if (! $isOwner) {
            return;
        }

        $base = $this->context->requireWorkspace()->baseCurrency();
        $csv = $this->csv($folder, 'envelopes', ['id', 'counts_from', 'category', 'currency', 'amount', 'rollover']);
        $names = Category::query()->pluck('name', 'id');
        foreach (EnvelopeAllocation::query()->lazyById(500) as $row) {
            $csv->add([$row->id, $row->month_on, (string) $names->get($row->category_id), $base, $this->amount($row->allocated_amount, $base), $row->rollover]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function goals(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'goals', ['id', 'name', 'status', 'currency', 'target', 'saved', 'target_on', 'account']);
        /** @var Goal $goal */
        foreach ($own(Goal::query()->withSaved()->with('account'))->lazyById(500) as $goal) {
            $csv->add([
                $goal->id, $goal->name, $goal->status, $goal->currency, $this->amount($goal->target_amount, $goal->currency), $this->amount((int) $goal->saved, $goal->currency),
                $goal->target_on, $goal->account?->isVisibleTo($user) ? $goal->account->name : null,
            ]);
        }
        $csv->close();

        $csv = $this->csv($folder, 'goal_contributions', ['id', 'goal', 'date', 'currency', 'amount', 'note', 'transaction_id', 'recorded_by']);
        /** @var GoalContribution $contribution */
        foreach ($own(GoalContribution::query()->whereHas('goal')->with(['goal', 'transaction', 'creator']))->lazyById(500) as $contribution) {
            $csv->add([
                $contribution->id, $contribution->goal->name, $contribution->contributed_on, $contribution->goal->currency, $this->amount($contribution->amount, $contribution->goal->currency),
                $contribution->note, $contribution->transaction?->isVisibleTo($user) ? $contribution->transaction_id : null, $contribution->creator?->name,
            ]);
        }
        $csv->close();
    }

    /**
     * What the bank agreed on, the statements as the screen shows them, and the rewards. They belong to whom the account belongs to.
     *
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function cards(User $user, \Closure $own, string $folder): void
    {
        /** @var array<string, Account> $accounts */
        $accounts = $own(Account::query()->visibleTo($user)->where('type', Account::CREDIT_CARD))->get()->keyBy('id')->all();
        $csv = $this->csv($folder, 'credit_cards', ['account', 'currency', 'limit', 'statement_day', 'due_day', 'min_payment_percent', 'monthly_interest_rate',
            'annual_fee', 'annual_fee_month', 'late_fee', 'cash_advance_fee_percent', 'reward_type', 'reward_rate']);
        foreach (CreditCard::query()->whereIn('account_id', array_keys($accounts))->lazyById(500) as $card) {
            $csv->add([
                $accounts[$card->account_id]->name, $card->currency, $this->amount($card->limit->amount, $card->currency), $card->statement_day, $card->due_day,
                $card->min_payment_percent, $card->monthly_interest_rate, $this->amount($card->annual_fee->amount, $card->currency), $card->annual_fee_month,
                $this->amount($card->late_fee->amount, $card->currency), $card->cash_advance_fee_percent, $card->reward_type, $card->reward_rate,
            ]);
        }
        $csv->close();

        $csv = $this->csv($folder, 'card_statements', ['id', 'account', 'starts_on', 'ends_on', 'due_on', 'currency', 'statement_balance', 'paid', 'status']);
        $today = app(ExchangeRates::class)->today();
        foreach ($accounts as $account) {
            $ledger = CardLedger::read([$account->id => CardLedger::FROM_THE_BEGINNING], $this->context)[$account->id];
            foreach (CardStatement::query()->where('account_id', $account->id)->orderBy('period_end_on')->get() as $statement) {
                $state = new StatementState($statement, $ledger, $today);
                $csv->add([
                    $statement->id, $account->name, $statement->period_start_on, $statement->period_end_on, $statement->due_on, $account->currency,
                    $this->amount($state->balance, $account->currency), $this->amount($state->paid, $account->currency), $state->status(),
                ]);
            }
        }
        $csv->close();

        $csv = $this->csv($folder, 'card_rewards', ['id', 'account', 'date', 'kind', 'currency', 'amount', 'points', 'note']);
        foreach (CardReward::query()->whereIn('account_id', array_keys($accounts))->lazyById(500) as $reward) {
            $isMoney = $reward->kind === CreditCard::CASHBACK;
            $csv->add([
                $reward->id, $accounts[$reward->account_id]->name, $reward->earned_on, $reward->kind, $isMoney ? $reward->currency : null,
                $isMoney ? $this->amount($reward->value, $reward->currency) : null, $isMoney ? null : $reward->value, $reward->note,
            ]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function holdings(User $user, \Closure $own, bool $isOwner, string $folder): void
    {
        $csv = $this->csv($folder, 'holdings', ['id', 'name', 'type', 'currency', 'grams', 'karat', 'purchase_amount', 'purchased_on', 'return_rate', 'payout_frequency', 'payout_amount', 'account', 'matures_on', 'ended_on', 'private']);
        $valuations = $this->csv($folder, 'holding_valuations', ['id', 'holding', 'date', 'currency', 'amount']);
        /** @var Holding $holding */
        foreach ($own(Holding::query()->visibleTo($user)->with(['payoutAccount', 'valuations']))->lazyById(500) as $holding) {
            $csv->add([
                $holding->id, $holding->name, $holding->type, $holding->currency, $holding->grams, $holding->karat, $this->money($holding->purchase()), $holding->purchased_on,
                $holding->return_rate, $holding->payout_frequency, $holding->payout_amount === null ? null : $this->amount($holding->payout_amount, $holding->currency),
                $holding->payoutAccount?->isVisibleTo($user) ? $holding->payoutAccount->name : null, $holding->matures_on, $holding->ended_on, $holding->isPrivate(),
            ]);
            foreach ($holding->valuations as $valuation) {
                $valuations->add([$valuation->id, $holding->name, $valuation->valued_on, $holding->currency, $this->amount($valuation->amount, $holding->currency)]);
            }
        }
        $csv->close();
        $valuations->close();
        if (! $isOwner) {
            return;
        }

        $csv = $this->csv($folder, 'metal_prices', ['date', 'metal', 'karat', 'currency', 'price']);
        foreach (MetalPrice::query()->where('workspace_id', $this->context->requireWorkspace()->workspaceId())->lazyById(500) as $price) {
            $csv->add([$price->price_on, $price->metal, $price->karat, $price->currency, $price->price_per_gram]);
        }
        $csv->close();
    }

    /** Only ever their own, also in a workspace that is theirs. Most people have none, and then there is no file. */
    private function zakat(User $user, string $folder): void
    {
        $profile = ZakatProfile::query()->of($user->id)->first();
        if ($profile !== null) {
            $csv = $this->csv($folder, 'zakat_profile', ['starts_on', 'calendar', 'nisab_basis']);
            $csv->add([$profile->hawl_starts_on, $profile->calendar, $profile->nisab_basis]);
            $csv->close();
        }
        $calculations = ZakatCalculation::query()->of($user->id);
        if ($calculations->doesntExist()) {
            return;
        }
        $csv = $this->csv($folder, 'zakat', ['id', 'due_on', 'date', 'calendar', 'nisab_basis', 'currency', 'nisab', 'zakatable', 'zakat', 'paid']);
        $payments = $this->csv($folder, 'zakat_payments', ['zakat_id', 'date', 'currency', 'amount', 'status', 'transaction_id']);
        foreach ($calculations->with('payments')->lazyById(500) as $calculation) {
            $currency = $calculation->currency;
            $csv->add([
                $calculation->id, $calculation->due_on, $calculation->calculated_on, $calculation->calendar, $calculation->nisab_basis, $currency,
                $this->amount($calculation->nisab_amount, $currency), $this->amount($calculation->zakatable_amount, $currency), $this->amount($calculation->due_amount, $currency), $this->money($calculation->paid()),
            ]);
            foreach ($calculation->payments as $payment) {
                $paid = $payment->known();
                $payments->add([$calculation->id, $paid['paid_on'], $paid['currency'], $this->amount($paid['amount'], $paid['currency']), $paid['status'], $payment->isSeen() ? $payment->transaction_id : null]);
            }
        }
        $csv->close();
        $payments->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function costCenters(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'cost_centers', ['id', 'type', 'name', 'plate', 'model', 'archived']);
        /** @var CostCenter $costCenter */
        foreach ($own(CostCenter::query())->lazyById(500) as $costCenter) {
            $csv->add([$costCenter->id, $costCenter->type, $costCenter->name, $costCenter->plate, $costCenter->model, $costCenter->is_archived]);
        }
        $csv->close();

        $names = CostCenter::query()->pluck('name', 'id');
        $seesExpenses = $this->context->can('transactions.view');
        $csv = $this->csv($folder, 'asset_logs', ['id', 'cost_center', 'date', 'odometer', 'fuel_liters', 'full_tank', 'note', 'transaction_id']);
        /** @var AssetLog $log */
        foreach ($own(AssetLog::query()->with('transaction'))->lazyById(500) as $log) {
            $csv->add([
                $log->id, $names->get($log->cost_center_id), $log->logged_on, $log->odometer, $log->fuel_liters, $log->is_full_tank, $log->note,
                $seesExpenses && $log->transaction?->isVisibleTo($user) ? $log->transaction_id : null,
            ]);
        }
        $csv->close();

        $csv = $this->csv($folder, 'asset_reminders', ['id', 'cost_center', 'title', 'status', 'due_on', 'due_odometer', 'repeat_months', 'repeat_distance', 'currency', 'amount', 'last_done_on']);
        /** @var AssetReminder $reminder */
        foreach ($own(AssetReminder::query())->lazyById(500) as $reminder) {
            $csv->add([
                $reminder->id, $names->get($reminder->cost_center_id), $reminder->title, $reminder->status, $reminder->due_on, $reminder->due_odometer, $reminder->repeat_months,
                $reminder->repeat_distance, $reminder->currency, $this->money($reminder->amount), $reminder->last_done_on,
            ]);
        }
        $csv->close();
    }

    /**
     * Only a company has them. Without any there is no file.
     *
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function branchesAndDepartments(\Closure $own, string $folder): void
    {
        /** @var Collection<int, Branch> $branches */
        $branches = $this->context->can('branches.view') ? $own(Branch::query())->orderBy('id')->get() : collect();
        if ($branches->isNotEmpty()) {
            $csv = $this->csv($folder, 'branches', ['id', 'name', 'code', 'archived']);
            $branches->each(fn (Branch $branch) => $csv->add([$branch->id, $branch->name, $branch->code, $branch->is_archived]));
            $csv->close();
        }
        /** @var Collection<int, Department> $departments */
        $departments = $this->context->can('departments.view') ? $own(Department::query())->orderBy('id')->get() : collect();
        if ($departments->isNotEmpty()) {
            $names = Department::query()->pluck('name', 'id');
            $csv = $this->csv($folder, 'departments', ['id', 'name', 'parent', 'archived']);
            $departments->each(fn (Department $department) => $csv->add([$department->id, $department->name, $names->get((string) $department->parent_id), $department->is_archived]));
            $csv->close();
        }
    }

    /** Their own what-if scenarios, with a row for each change. Nobody has those of somebody else. A scheduled item they do not see has no name. */
    private function scenarios(User $user, string $folder): void
    {
        $items = ScheduledItem::query()->visibleTo($user)->pluck('title', 'id');
        $csv = $this->csv($folder, 'scenarios', ['id', 'name', 'kind', 'title', 'direction', 'starts_on', 'amount', 'currency']);
        foreach (Scenario::query()->visibleTo($user)->lazyById(500) as $scenario) {
            foreach ($scenario->adjustments as $one) {
                $amount = $one['amount'] ?? null;
                $csv->add([
                    $scenario->id, $scenario->name, $one['type'], isset($one['item_id']) ? $items->get($one['item_id']) : $one['title'] ?? null, $one['direction'] ?? null, $one['on'] ?? $one['from'] ?? null,
                    $amount === null ? null : $this->amount($amount['amount'], $amount['currency']), $amount['currency'] ?? null,
                ]);
            }
        }
        $csv->close();
    }

    /**
     * What they wrote to Claude and its answers. Only ever their own, also in a workspace that is theirs. Of a photo only that
     * there is one: it is kept for some days, and what was saved from it is among the files.
     */
    private function chats(User $user, string $folder): void
    {
        $messages = DB::table('assistant_messages as m')->join('assistant_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->leftJoin('assistant_photos as p', 'p.message_id', '=', 'm.id')
            ->where('c.workspace_id', $this->context->requireWorkspace()->workspaceId())->where('c.user_id', $user->id)
            ->where(fn ($some) => $some->where('m.content', '!=', '')->orWhereNotNull('p.message_id'));
        if ($messages->doesntExist()) {
            return;
        }
        $csv = $this->csv($folder, 'chats', ['id', 'title', 'recorded_at', 'role', 'text']);
        foreach ($messages->select(['m.id', 'c.id as chat', 'c.title', 'm.created_at', 'm.role', 'm.content', 'p.message_id as photo'])->lazyById(500, 'm.id', 'id') as $row) {
            $csv->add([$row->chat, $row->title, Carbon::parse($row->created_at)->toIso8601ZuluString(), $row->role, implode(': ', array_filter([$row->photo === null ? '' : (string) __('assistant::chat.photo'), $row->content], fn (string $part) => $part !== ''))]);
        }
        $csv->close();
    }

    /** What Claude wrote about their months: a row for its line and one for each point. Only ever their own, like the chats. */
    private function insights(User $user, string $folder): void
    {
        $insights = Insight::query()->of($user->id)->where('status', Insight::DONE);
        if ($insights->doesntExist()) {
            return;
        }
        $csv = $this->csv($folder, 'insights', ['month', 'recorded_at', 'title', 'text', 'currency', 'amount']);
        foreach ($insights->lazyById(500) as $insight) {
            $about = [$insight->month, $insight->written_at?->toIso8601ZuluString()];
            $csv->add([...$about, null, $insight->headline, null, null]);
            foreach ($insight->points ?? [] as $point) {
                $amount = $point['amount'] === null ? null : Money::fromArray($point['amount']);
                $csv->add([...$about, $point['title'], $point['text'], $amount?->currency, $this->money($amount)]);
            }
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function accounts(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'accounts', ['id', 'name', 'type', 'currency', 'opening_on', 'opening_balance', 'balance', 'institution', 'last_four', 'private', 'archived']);
        /** @var Account $account */
        foreach ($own(Account::query()->visibleTo($user))->lazyById(500) as $account) {
            $csv->add([
                $account->id, $account->name, $account->type, $account->currency, $account->opening_on->toDateString(),
                $this->amount($account->opening_balance->amount, $account->currency), $this->amount($account->current_balance->amount, $account->currency),
                $account->institution, $account->last_four, $account->isPrivate(), $account->is_archived,
            ]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function reconciliations(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'reconciliations', ['id', 'account', 'date', 'currency', 'statement_balance', 'app_balance', 'difference', 'note']);
        $query = Reconciliation::query()->whereIn('account_id', Account::query()->visibleTo($user)->select('id'));
        $names = Account::query()->visibleTo($user)->pluck('name', 'id');
        /** @var Reconciliation $row */
        foreach ($own($query)->lazyById(500) as $row) {
            $csv->add([
                $row->id, (string) $names->get($row->account_id), $row->statement_on, $row->currency,
                $this->amount($row->statement_balance->amount, $row->currency), $this->amount($row->app_balance->amount, $row->currency),
                $this->amount($row->difference->amount, $row->currency), $row->note,
            ]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function scheduled(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'scheduled_items', ['id', 'title', 'kind', 'direction', 'account', 'currency', 'amount', 'frequency', 'interval',
            'starts_on', 'ends_on', 'total_occurrences', 'next_on', 'posting_mode', 'status', 'private', 'total', 'paid_before', 'annual_rate', 'rate_method', 'turn', 'fee']);
        /** @var ScheduledItem $item */
        foreach ($own(ScheduledItem::query()->visibleTo($user)->with('account'))->lazyById(500) as $item) {
            $csv->add([
                $item->id, $item->title, $item->kind, $item->direction, $item->account->name, $item->currency, $this->amount($item->amount->amount, $item->currency),
                $item->frequency, $item->interval, $item->starts_on, $item->ends_on, $item->total_occurrences, $item->next_on, $item->posting_mode, $item->status, $item->isPrivate(),
                $item->total === null ? null : $this->amount($item->total->amount, $item->currency), $item->total === null ? null : $item->paid_before, $item->annual_rate, $item->rate_method, $item->turn,
                $item->fee === null ? null : $this->amount($item->fee->amount, $item->currency),
            ]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function categories(\Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'categories', ['id', 'name', 'parent', 'kind', 'archived']);
        /** @var Category $category */
        foreach ($own(Category::query()->with('parent'))->lazyById(500) as $category) {
            $csv->add([$category->id, $category->name, $category->parent?->name, $category->kind, $category->is_archived]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function contacts(\Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'contacts', ['id', 'name', 'phone', 'email', 'client', 'vendor', 'employee', 'person', 'notes', 'archived']);
        /** @var Contact $contact */
        foreach ($own(Contact::query())->lazyById(500) as $contact) {
            $csv->add([
                $contact->id, $contact->name, $contact->phone, $contact->email,
                $contact->is_client, $contact->is_vendor, $contact->is_employee, $contact->is_person, $contact->notes, $contact->is_archived,
            ]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function dues(\Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'dues', ['id', 'contact', 'direction', 'kind', 'title', 'currency', 'amount', 'settled', 'due_on', 'status', 'notes']);
        /** @var Due $due */
        foreach ($own(Due::query()->with('contact'))->lazyById(500) as $due) {
            $csv->add([
                $due->id, $due->contact->name, $due->direction, $due->kind, $due->title, $due->currency,
                $this->amount($due->amount->amount, $due->currency), $this->amount($due->settled->amount, $due->currency),
                (string) $due->getRawOriginal('due_on'), $due->status, $due->notes,
            ]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function payments(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'due_payments', ['id', 'due_id', 'transaction_id', 'date', 'currency', 'amount', 'status']);
        /** @var DuePayment $payment */
        foreach ($own(DuePayment::query()->with('transaction'))->lazyById(500) as $payment) {
            $csv->add([
                $payment->id, $payment->due_id,
                // Somebody else's private one: the payment list on the screen leaves it out too.
                $payment->transaction->isVisibleTo($user) ? $payment->transaction_id : null,
                $payment->transaction->occurred_on, $payment->currency, $this->amount($payment->amount->amount, $payment->currency), $payment->transaction->status,
            ]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function transactions(User $user, \Closure $own, string $folder): void
    {
        $base = $this->context->requireWorkspace()->baseCurrency();
        // A row for each line: a transaction that is split over categories has several, with the same id.
        $csv = $this->csv($folder, 'transactions', ['id', 'date', 'type', 'direction', 'status', 'account', 'currency', 'amount', 'base_currency', 'base_amount',
            'category', 'contact', 'description', 'note', 'tags', 'transfer_id', 'private', 'void_reason', 'recorded_by', 'recorded_at', 'branch', 'department']);
        $branches = $this->context->can('branches.view') ? Branch::query()->pluck('name', 'id') : collect();
        $departments = $this->context->can('departments.view') ? Department::query()->pluck('name', 'id') : collect();
        $query = Transaction::query()->visibleTo($user)->with(['account', 'contact', 'lines.category', 'tags', 'creator']);
        /** @var Transaction $transaction */
        foreach ($own($query)->lazyById(500) as $transaction) {
            /** @var TransactionLine $line */
            foreach ($transaction->lines as $line) {
                $csv->add([
                    $transaction->id, $transaction->occurred_on, $transaction->type, $transaction->direction, $transaction->status,
                    $transaction->account->name, $transaction->currency,
                    $this->amount((int) $line->getRawOriginal('amount'), $transaction->currency), $base, $this->amount((int) $line->getRawOriginal('base_amount'), $base),
                    $line->category?->name, $transaction->contact?->name, $transaction->description, $line->note,
                    $transaction->tags->pluck('name')->implode(', '), $transaction->transfer_group_id, $transaction->isPrivate(), $transaction->void_reason,
                    $transaction->creator?->name, $transaction->created_at->toIso8601ZuluString(),
                    $branches->get((string) $transaction->branch_id), $departments->get((string) $line->department_id),
                ]);
            }
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function sharedExpenses(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'shared_expenses', ['id', 'transaction_id', 'title', 'group_label', 'currency', 'total', 'own_part', 'due_on']);
        $shares = $this->csv($folder, 'shares', ['shared_expense_id', 'contact', 'due_id', 'currency', 'amount', 'settled']);
        /** @var SharedExpense $split */
        foreach ($own(SharedExpense::query()->visibleTo($user)->with(['transaction', 'shares.contact', 'shares.due']))->lazyById(500) as $split) {
            $total = $split->total();
            $csv->add([$split->id, $split->transaction_id, $split->title, $split->group_label, $total->currency, $this->money($total), $this->money($split->ownPart()), $split->due_on]);
            /** @var Share $share */
            foreach ($split->shares->whereNotNull('contact_id') as $share) {
                $shares->add([$split->id, $share->contact?->name, $share->due_id, $total->currency, $this->amount($share->amount, $total->currency), $this->money($share->due?->settled)]);
            }
        }
        $csv->close();
        $shares->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function projects(\Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'projects', ['id', 'name', 'contact', 'status', 'billing_type', 'currency', 'contract_amount', 'hourly_rate', 'budget', 'starts_on', 'ends_on', 'notes']);
        $milestones = $this->csv($folder, 'milestones', ['id', 'project', 'title', 'currency', 'amount', 'due_on', 'status']);
        /** @var Project $project */
        foreach ($own(Project::query()->with(['contact', 'milestones']))->lazyById(500) as $project) {
            $csv->add([
                $project->id, $project->name, $project->contact->name, $project->status, $project->billing_type, $project->currency,
                $this->money($project->contract), $this->money($project->hourly_rate), $this->money($project->budget), $project->starts_on, $project->ends_on, $project->notes,
            ]);
            /** @var Milestone $milestone */
            foreach ($project->milestones as $milestone) {
                $milestones->add([$milestone->id, $project->name, $milestone->title, $milestone->currency, $this->money($milestone->amount), $milestone->due_on, $milestone->status]);
            }
        }
        $csv->close();
        $milestones->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function invoices(\Closure $own, bool $isOwner, string $folder): void
    {
        $csv = $this->csv($folder, 'invoices', ['id', 'number', 'status', 'contact', 'email', 'phone', 'project', 'currency', 'subtotal', 'discount', 'total', 'paid', 'issued_on', 'due_on', 'locale', 'notes']);
        $items = $this->csv($folder, 'invoice_items', ['invoice_id', 'description', 'quantity', 'currency', 'price', 'total']);
        /** @var Invoice $invoice */
        foreach ($own(Invoice::query()->with(['contact', 'project', 'due', 'items']))->lazyById(500) as $invoice) {
            $client = Parties::client($invoice);
            $csv->add([
                $invoice->id, $invoice->number, $invoice->status, $client['name'], $client['email'], $client['phone'], $invoice->project?->name, $invoice->currency,
                $this->money($invoice->subtotal), $this->money($invoice->discount), $this->money($invoice->total), $this->money($invoice->due?->settled),
                $invoice->issued_on, $invoice->due_on, $invoice->language, $invoice->notes,
            ]);
            /** @var InvoiceItem $item */
            foreach ($invoice->items as $item) {
                $items->add([$invoice->id, $item->description, $item->shortQuantity(), $invoice->currency, $this->amount($item->unit_amount, $invoice->currency), $this->amount($item->amount, $invoice->currency)]);
            }
        }
        $csv->close();
        $items->close();

        if ($isOwner) {
            $csv = $this->csv($folder, 'invoice_settings', ['business_name', 'tagline', 'address', 'payment_details', 'notes']);
            $settings = InvoiceSettings::current();
            $csv->add([$settings->business_name, $settings->tagline, $settings->address, $settings->payment_details, $settings->default_notes]);
            $csv->close();
        }
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function time(\Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'time', ['id', 'date', 'project', 'worked_by', 'minutes', 'billable', 'note']);
        /** @var TimeEntry $entry */
        foreach ($own(TimeEntry::query()->with(['project', 'user']), 'user_id')->lazyById(500) as $entry) {
            $csv->add([$entry->id, $entry->worked_on, $entry->project->name, $entry->user->name, $entry->minutes, $entry->is_billable, $entry->note]);
        }
        $csv->close();
    }

    /**
     * @param  \Closure(Builder<covariant Model>, string=): Builder<covariant Model>  $own
     */
    private function files(User $user, \Closure $own, string $folder): void
    {
        $csv = $this->csv($folder, 'files', ['file', 'kind', 'record', 'record_id', 'uploaded_at']);
        /** @var Attachment $attachment */
        foreach ($own(Attachment::query(), 'uploaded_by')->lazyById(200) as $attachment) {
            if (! $this->gate->forUser($user)->allows('view', $attachment)) {
                continue;
            }
            // The id in front, so that two files called receipt.jpg do not become one.
            $name = $attachment->id.'-'.mb_substr(self::safe(FileName::forDownload($attachment->original_name, FileType::from($attachment->mime))), -80);
            $source = Storage::disk($attachment->disk)->readStream($attachment->path);
            if ($source === null) {
                // One lost file must not keep somebody from the rest of their data.
                report(new RuntimeException("The file of attachment [{$attachment->id}] is missing on the disk [{$attachment->disk}]."));
                $csv->add(['', $attachment->kind, $attachment->attachable_type, $attachment->attachable_id, $attachment->created_at->toIso8601ZuluString()]);

                continue;
            }
            if (! is_dir($folder.'/files')) {
                mkdir($folder.'/files', 0700);
            }
            $isCopied = file_put_contents("{$folder}/files/{$name}", $source) !== false;
            fclose($source);
            if (! $isCopied) {
                throw new RuntimeException('Could not write a file of the export.');
            }
            $csv->add(['files/'.$name, $attachment->kind, $attachment->attachable_type, $attachment->attachable_id, $attachment->created_at->toIso8601ZuluString()]);
        }
        $csv->close();
    }

    /** As a file or a folder on every system. */
    public static function safe(string $name): string
    {
        return trim((string) preg_replace('~[\\\\/:*?"<>|\p{Cc}]+~u', ' ', $name), ' .');
    }

    /**
     * @param  list<string>  $columns
     */
    private function csv(string $folder, string $name, array $columns): Csv
    {
        return new Csv("{$folder}/{$name}.csv", array_map(fn (string $column): string => (string) __("account_data::export.columns.{$column}"), $columns));
    }

    private function money(?Money $money): ?string
    {
        return $money === null ? null : $this->amount($money->amount, $money->currency);
    }

    private function amount(int $minor, string $currency): string
    {
        $this->minorUnits ??= Currency::query()->pluck('minor_unit', 'code')->map(fn (mixed $unit): int => (int) $unit)->all();

        return Csv::amount($minor, $this->minorUnits[$currency] ?? 2);
    }
}
