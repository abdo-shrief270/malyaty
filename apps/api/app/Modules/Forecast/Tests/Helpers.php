<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Forecast\Support\ForecastContributors;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';
require_once __DIR__.'/../../Goals/Tests/Helpers.php';

/** A contributor of a module that comes later, such as credit cards. It is asked as long as `transactions.view` is held. */
function contributeLater(Closure $movements, string $permission = 'transactions.view'): string
{
    $contributor = new class($movements, $permission) implements ForecastContributor
    {
        public function __construct(private readonly Closure $movements, private readonly string $permission) {}

        public function permission(): string
        {
            return $this->permission;
        }

        public function movements(Window $window): iterable
        {
            return ($this->movements)($window);
        }
    };
    app()->instance($contributor::class, $contributor);
    app(ForecastContributors::class)->register('accounts', $contributor::class);

    return $contributor::class;
}

function cardStatement(string $on, int $full, int $minimum = 0): Closure
{
    return fn (Window $window) => [new Movement(
        plannedOn: $on, amount: Money::of(-($window->cardInFull ? $full : $minimum), 'EGP'), group: Movement::CARD, kind: 'card_statement', record: ['card_statement', 'cs-'.$on], title: 'Nile Bank card',
    )];
}

/** A due in either direction, of the owner. */
function owed(Workspace $workspace, string $direction, int $amount, ?string $day, string $title = 'Work', string $currency = 'EGP'): Due
{
    $contact = contactOf($workspace, 'Al Noor '.uniqid());

    return Tenants::within($workspace, fn () => app(CreateModuleDue::class)->handle(Due::LOAN, null, contactId: $contact->id, direction: $direction, title: $title, amount: Money::of($amount, $currency), dueOn: $day), as: $workspace->owner);
}

/** Something that repeats every month from a day on. */
function monthly(Workspace $workspace, Account $account, string $title, int $amount, string $startsOn, string $kind = 'recurring_expense', array $data = [], ?User $by = null)
{
    return repeatingItem($workspace, $account, ['kind' => $kind, 'title' => $title, 'amount' => ['amount' => $amount, 'currency' => $account->currency], 'schedule' => ['frequency' => 'monthly', 'starts_on' => $startsOn], ...$data], $by);
}

/** Everything the log says about what somebody could read, as one text. */
function wholeActivityLog(Workspace $workspace): string
{
    return DB::table('activity_log')->where('workspace_id', $workspace->id)->get()->toJson();
}
