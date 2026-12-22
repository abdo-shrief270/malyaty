<?php

namespace App\Modules\Kernel\Entitlements;

use App\Modules\Kernel\Http\Errors\ApiException;

/**
 * Plan limits for the bound workspace (docs/04-modules-and-onboarding.md §7). The Entitlements module binds the
 * real implementation; until it does, nothing is limited.
 */
interface Quota
{
    /**
     * Counts usage of a metered metric (ai_credits, webhook_events, api_requests, storage_bytes).
     *
     * @throws ApiException `429 quota_exceeded` when the plan's limit would be passed; nothing is counted then
     */
    public function consume(string $metric, int $amount = 1): void;

    /**
     * For limits on something that is counted elsewhere, such as members: refuses when `$current + $adding` would
     * pass the plan's limit.
     *
     * @throws ApiException `429 quota_exceeded`
     */
    public function ensureRoom(string $metric, int $current, int $adding = 1): void;

    /** Gives usage back, for metrics that keep a running total such as storage_bytes when a file is deleted. */
    public function release(string $metric, int $amount = 1): void;
}
