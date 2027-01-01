<?php

namespace App\Modules\PeopleLedger\Widgets;

use App\Modules\Contacts\Models\Due;
use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\PeopleLedger\Http\Resources\PersonBalanceResource;
use App\Modules\PeopleLedger\Support\PeopleBalances;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** `PeopleBalancesWidget` in the contract: the first page of GET /people-balances. */
final class PeopleBalancesWidget implements WidgetSource
{
    public function __construct(private readonly PeopleBalances $balances) {}

    public function data(): mixed
    {
        if (Gate::denies('viewAny', Due::class)) {
            // The capabilities ask for the permission of this module only.
            return null;
        }

        return CursorPage::respond($this->balances->contacts(), new Request(['limit' => '5']), PersonBalanceResource::class, ['totals' => $this->balances->totals()])->getData();
    }
}
