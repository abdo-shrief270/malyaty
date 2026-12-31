<?php

namespace App\Modules\SharedExpenses;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Contacts\Support\PaymentCategories;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\SharedExpenses\Listeners\KeepExpenseSplit;
use App\Modules\SharedExpenses\Models\Share;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class SharedExpensesServiceProvider extends ServiceProvider
{
    /** All of this also while the module is off: what is split stays split. */
    public function boot(): void
    {
        // The `subject_type` in the activity log, and the origin of the dues.
        Relation::morphMap(['shared_expense' => SharedExpense::class]);

        $this->app->make(SystemCategories::class)->define(new SystemCategory(SharedExpense::PAID_FOR_OTHERS, Category::EXPENSE, 'shared_expenses::categories.paid_for_others', 'hand-helping', '#525E76', isCounted: false));
        // What the others pay back is no income, as for a loan.
        $this->app->make(PaymentCategories::class)->register(Due::SHARED_EXPENSE, Due::RECEIVABLE, Loans::PAID_BACK_TO_ME);

        $this->app->make(CategoryUsage::class)->register('shared_expenses', fn (string $id): bool => SharedExpense::query()->where('category_id', $id)->exists());
        $this->app->make(ContactUsage::class)->register('shared_expenses', fn (string $id): bool => Share::query()->where('contact_id', $id)->exists());

        $this->app->make(TransactionHolds::class)->register('shared_expenses', KeepExpenseSplit::holds(...));
        Event::listen('eloquent.saving: '.Transaction::class, [KeepExpenseSplit::class, 'savingTransaction']);
        Event::listen('eloquent.creating: '.DuePayment::class, [KeepExpenseSplit::class, 'creatingPayment']);
    }
}
