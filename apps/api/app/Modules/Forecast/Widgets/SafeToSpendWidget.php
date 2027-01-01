<?php

namespace App\Modules\Forecast\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Forecast\Support\SafeToSpend;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/** `SafeToSpend` in the contract, and nothing for who may not see the accounts: a widget has one permission in the manifest. */
final class SafeToSpendWidget implements WidgetSource
{
    public function __construct(private readonly SafeToSpend $safeToSpend, private readonly WorkspaceContext $context) {}

    public function data(): mixed
    {
        return $this->context->can('accounts.view') ? $this->safeToSpend->of() : null;
    }
}
