<?php

namespace App\Modules\PeopleLedger;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DueHolds;
use App\Modules\Contacts\Support\DueStarts;
use App\Modules\Contacts\Support\PaymentCategories;
use App\Modules\Contacts\Support\PrivateMoney;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\PeopleLedger\Listeners\KeepLoanTogether;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\PeopleLedger\Widgets\PeopleBalancesWidget;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class PeopleLedgerServiceProvider extends ServiceProvider
{
    /** All of this also while the module is off: what is recorded keeps its meaning. */
    public function boot(): void
    {
        $categories = $this->app->make(SystemCategories::class);
        foreach ([
            Loans::LENT => [Category::EXPENSE, 'hand-coins'],
            Loans::PAID_BACK_BY_ME => [Category::EXPENSE, 'undo-2'],
            Loans::BORROWED => [Category::INCOME, 'handshake'],
            Loans::PAID_BACK_TO_ME => [Category::INCOME, 'undo-2'],
        ] as $key => [$kind, $icon]) {
            $categories->define(new SystemCategory($key, $kind, 'people_ledger::categories.'.$key, $icon, '#525E76', isCounted: false));
        }
        $payments = $this->app->make(PaymentCategories::class);
        $payments->register(Due::LOAN, Due::RECEIVABLE, Loans::PAID_BACK_TO_ME);
        $payments->register(Due::LOAN, Due::PAYABLE, Loans::PAID_BACK_BY_ME);
        $this->app->make(PrivateMoney::class)->register(Due::LOAN, fn (Due $due): bool => Loans::moneyOf($due->id)->where('visibility', Transaction::VISIBILITY_PRIVATE)->exists());
        $this->app->make(DueStarts::class)->register(Due::LOAN, Loans::daysOf(...));

        $this->app->make(TransactionHolds::class)->register('people_ledger', KeepLoanTogether::holds(...));
        $this->app->make(DueHolds::class)->register('people_ledger', KeepLoanTogether::holdsDues(...));
        Event::listen('eloquent.updating: '.Transaction::class, [KeepLoanTogether::class, 'updatingTransaction']);
        Event::listen('eloquent.updating: '.Due::class, [KeepLoanTogether::class, 'updatingDue']);
        Event::listen('eloquent.creating: '.DuePayment::class, [KeepLoanTogether::class, 'creatingPayment']);
        $this->app->make(WidgetSources::class)->register('people_balances', PeopleBalancesWidget::class);
    }
}
