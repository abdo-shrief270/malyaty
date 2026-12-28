<?php

namespace App\Modules\Kernel\Tenancy;

/**
 * What every module may know about the tenant. The Tenancy module's Workspace model implements it.
 */
interface Workspace
{
    public function workspaceId(): string;

    /** `personal` or `business`. */
    public function workspaceType(): string;

    /** ISO 4217 code of the base currency. */
    public function baseCurrency(): string;

    /** IANA timezone in which business dates are read. */
    public function workspaceTimezone(): string;
}
