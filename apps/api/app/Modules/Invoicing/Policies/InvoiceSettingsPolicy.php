<?php

namespace App\Modules\Invoicing\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Also decides about the logo, as the attachment of the settings. */
final class InvoiceSettingsPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'invoicing';
    }

    public function update(Authenticatable $user, Model $model): bool
    {
        return $this->may('manage') && $this->reachable($user, $model);
    }
}
