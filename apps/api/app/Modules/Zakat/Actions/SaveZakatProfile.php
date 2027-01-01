<?php

namespace App\Modules\Zakat\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Zakat\Models\ZakatProfile;
use App\Modules\Zakat\Support\Estimator;
use App\Modules\Zakat\Support\Item;
use App\Modules\Zakat\Support\MemberTurn;
use App\Modules\Zakat\Support\Refused;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Says how the zakat of the acting member is worked out. What was calculated before stays. */
final class SaveZakatProfile
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly Estimator $estimator,
        private readonly MemberTurn $turn,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{nisab_basis?: string, calendar?: string, hawl_starts_on?: string|null, choices?: list<array{type: string, id: string, counts: bool}>}  $data  only what changes; `choices` takes the place of all
     */
    public function handle(array $data): ZakatProfile
    {
        return DB::transaction(function () use ($data): ZakatProfile {
            $this->turn->take();
            $profile = $this->estimator->profile();
            $profile->fill(Arr::only($data, ['nisab_basis', 'calendar', 'hawl_starts_on']));
            if ($profile->hawl_starts_on > $this->rates->today()) {
                throw Refused::fields(['hawl_starts_on' => 'day_to_come']);
            }
            if (isset($data['choices'])) {
                $profile->rules = $this->rules($data['choices']);
            }
            if (! $profile->exists || $profile->isDirty()) {
                $isNew = ! $profile->exists;
                $profile->save();
                $this->activity->record('zakat_profile.saved', $profile, [...$profile->only(['nisab_basis', 'calendar', 'hawl_starts_on']), 'is_new' => $isNew]);
            }

            return $profile;
        });
    }

    /**
     * @param  list<array{type: string, id: string, counts: bool}>  $choices
     * @return array<string, array<string, bool>>
     */
    private function rules(array $choices): array
    {
        $userId = (string) $this->context->userId();
        $there = [
            Item::ACCOUNT => $this->context->can('accounts.view') ? Account::query()->visibleTo($userId) : null,
            Item::HOLDING => $this->context->can('holdings.view') ? Holding::query()->visibleTo($userId) : null,
            Item::DUE => $this->context->can('dues.view') ? Due::query() : null,
            Item::SCHEDULED => $this->context->can('scheduled.view') ? ScheduledItem::query()->visibleTo($userId)->whereIn('kind', ScheduledItem::DEBTS) : null,
        ];
        $rules = $unknown = [];
        foreach ($there as $type => $query) {
            $of = array_filter($choices, fn (array $choice): bool => $choice['type'] === $type);
            $known = $of === [] || $query === null ? [] : $query->whereKey(array_column($of, 'id'))->pluck('id')->flip()->all();
            foreach ($of as $number => $choice) {
                if (isset($known[$choice['id']])) {
                    $rules[$type][$choice['id']] = $choice['counts'];
                } else {
                    // The same for what is not there and what somebody else keeps private.
                    $unknown["choices.{$number}.id"] = 'choice_unknown';
                }
            }
        }

        return $unknown === [] ? $rules : throw Refused::fields($unknown);
    }
}
