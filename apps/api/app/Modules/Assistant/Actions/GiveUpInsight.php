<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Models\Insight;
use App\Modules\Kernel\Entitlements\Quota;
use Illuminate\Support\Facades\DB;

/** Nothing was written about the month. The credit goes back, once. */
final class GiveUpInsight
{
    public function __construct(private readonly Quota $quota) {}

    /** @param  string  $reason  one of AiFailed */
    public function handle(string $askId, string $reason): void
    {
        DB::transaction(function () use ($askId, $reason): void {
            if (Insight::query()->awaited($askId)->update(['status' => Insight::FAILED, 'error' => $reason]) === 1) {
                $this->quota->release('ai_credits');
            }
        });
    }
}
