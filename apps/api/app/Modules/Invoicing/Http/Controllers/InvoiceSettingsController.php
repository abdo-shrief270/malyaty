<?php

namespace App\Modules\Invoicing\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Invoicing\Actions\SetInvoiceLogo;
use App\Modules\Invoicing\Actions\UpdateInvoiceSettings;
use App\Modules\Invoicing\Http\Requests\SaveInvoiceSettingsRequest;
use App\Modules\Invoicing\Http\Resources\InvoiceSettingsResource;
use App\Modules\Invoicing\Models\InvoiceSettings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class InvoiceSettingsController
{
    public function show(): InvoiceSettingsResource
    {
        Gate::authorize('viewAny', InvoiceSettings::class);

        return new InvoiceSettingsResource(InvoiceSettings::current());
    }

    public function update(SaveInvoiceSettingsRequest $request, UpdateInvoiceSettings $update): InvoiceSettingsResource
    {
        Gate::authorize('manage', InvoiceSettings::class);

        return new InvoiceSettingsResource($update->handle($request->fields()));
    }

    public function putLogo(Request $request, #[CurrentUser] User $user, SetInvoiceLogo $set): InvoiceSettingsResource
    {
        Gate::authorize('manage', InvoiceSettings::class);
        $request->validate(['file' => ['required', 'bail', 'file']]);

        return new InvoiceSettingsResource($set->handle($request->file('file'), $user->id));
    }

    public function deleteLogo(#[CurrentUser] User $user, SetInvoiceLogo $set): Response
    {
        Gate::authorize('manage', InvoiceSettings::class);
        $set->handle(null, $user->id);

        return response()->noContent();
    }
}
