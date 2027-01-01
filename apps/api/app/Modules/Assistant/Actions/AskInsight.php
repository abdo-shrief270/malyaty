<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Assistant\Jobs\WriteInsightJob;
use App\Modules\Assistant\Models\Insight;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Members;
use App\Modules\Assistant\Support\MonthFacts;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The member asks what Claude sees in a month. It writes in a job, in place of what it wrote about that month before. One
 * credit, given back when nothing comes. Nothing for the activity log: it is the member's own and changes nothing.
 */
final class AskInsight
{
    public function __construct(
        private readonly AiConsents $consents,
        private readonly Quota $quota,
        private readonly Members $members,
        private readonly MonthFacts $facts,
    ) {}

    /** @param  string  $month  Y-m */
    public function handle(User $user, string $month): void
    {
        $this->consents->ensure($user->id);
        if (! $this->facts->exist(InnerApi::for($user, $this->members->workspace()), $month)) {
            throw ApiException::conflict('insight_no_data', (string) __('assistant::errors.insight_no_data'));
        }

        $askId = Str::lower((string) Str::ulid());
        if ($this->isNew($user->id, $month, $askId)) {
            WriteInsightJob::dispatch($askId, $user->id, app()->getLocale())->afterCommit();
        }
    }

    /** False while one is being written. */
    private function isNew(string $userId, string $month, string $askId): bool
    {
        return DB::transaction(function () use ($userId, $month, $askId): bool {
            // Two requests at once take turns, also when there is no row for the month yet, and so does taking the agreement back.
            AiConsent::query()->where('user_id', $userId)->lock('for no key update')->first();
            $this->consents->ensure($userId);

            $insight = Insight::query()->of($userId)->where('month', $month)->lockForUpdate()->first();
            if ($insight?->status === Insight::THINKING && ! $insight->isLost()) {
                return false;
            }
            // The credit of a lost one was not given back, and its job finds nothing to give back any more: it pays for this one.
            if ($insight?->isLost() !== true) {
                $this->quota->consume('ai_credits');
            }
            Insight::query()->updateOrCreate(['user_id' => $userId, 'month' => $month], [
                'ask_id' => $askId, 'status' => Insight::THINKING, 'error' => null, 'headline' => null, 'points' => null, 'asked_at' => now(), 'written_at' => null,
            ]);

            return true;
        });
    }
}
