<?php

namespace App\Modules\Analytics\Support;

use App\Modules\Admin\Support\Platform;
use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Tenancy\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * How many people come, how far they get, what they use and who comes back. Counts of people and nothing else: no name, no
 * amount, no text of theirs is read. Suspended users are counted, those who are gone for good are not.
 */
final class Growth
{
    /** How many weeks of sign-ups `retention` has, by the days that were asked for. */
    public const array WEEKS = [7 => 4, 30 => 4, 90 => 12];

    /** The persona of a workspace the person owns, by the account type that was asked for. */
    public const array PERSONAS = ['all' => null, 'personal' => 'essentials', 'freelance' => 'freelancer'];

    private const int CACHED_SECONDS = 300;

    private const int WEEKS_AFTER = 4;

    public function __construct(private readonly Platform $platform, private readonly ModuleRegistry $modules) {}

    /**
     * @param  int  $days  a key of WEEKS
     * @param  string  $accountType  a key of PERSONAS
     * @return array<string, mixed> as `Growth` in the contract
     */
    public function of(int $days, string $accountType): array
    {
        $today = Days::today();

        return Cache::remember("analytics:growth:{$today->toDateString()}:{$days}:{$accountType}", self::CACHED_SECONDS, fn (): array => $this->platform->across(
            fn (): array => ManyRows::read(function () use ($today, $days, $accountType): array {
                $from = $today->subDays($days - 1);
                $persona = self::PERSONAS[$accountType];
                $users = $this->users($persona, $from, $days);
                $week = $this->uses(ProductEvent::APP_USED, $today->subDays(6), $persona)->distinct()->count('user_id');

                return [
                    'users' => $users,
                    'active' => ['week' => $week, 'share' => $users['total'] === 0 ? 0 : (int) round(100 * $week / $users['total'])],
                    'signups' => $this->signups($persona, $from, $days),
                    'steps' => $this->steps($persona, $from),
                    'modules' => $this->modules($persona, $today->subDays(6)),
                    'retention' => $this->retention($persona, $today, self::WEEKS[$days]),
                ];
            }),
        ));
    }

    /** @return array{total: int, new: int, new_before: int} */
    private function users(?string $persona, CarbonImmutable $from, int $days): array
    {
        $row = (array) $this->people($persona)
            ->selectRaw('count(*) as total')
            ->selectRaw('count(*) filter (where created_at >= ?) as new', [$from->utc()])
            ->selectRaw('count(*) filter (where created_at >= ? and created_at < ?) as new_before', [$from->subDays($days)->utc(), $from->utc()])
            ->first();

        return ['total' => (int) $row['total'], 'new' => (int) $row['new'], 'new_before' => (int) $row['new_before']];
    }

    /** @return list<array{date: string, count: int}> every day, also those without a sign-up */
    private function signups(?string $persona, CarbonImmutable $from, int $days): array
    {
        $counts = $this->people($persona)->where('created_at', '>=', $from->utc())
            ->selectRaw(Days::sql('created_at').' as day, count(*) as people', [Days::timezone()])->groupBy('day')->pluck('people', 'day');

        return array_map(function (int $day) use ($from, $counts): array {
            $date = $from->addDays($day)->toDateString();

            return ['date' => $date, 'count' => (int) ($counts[$date] ?? 0)];
        }, range(0, $days - 1));
    }

    /**
     * Each step is counted by itself: somebody can record a transaction without having confirmed their address.
     *
     * @return list<array{key: string, count: int}>
     */
    private function steps(?string $persona, CarbonImmutable $from): array
    {
        $ready = DB::table('workspace_members')->select('user_id')->whereIn('status', Activity::MEMBERSHIPS)->distinct();
        // What somebody who signed up in these days did cannot be older than they are.
        $recorded = DB::table('transactions')->select('created_by')->whereIn('status', Activity::RECORDED)->where('created_at', '>=', $from->utc())->distinct();
        $used = DB::table('product_events')->select('user_id')->selectRaw('max(occurred_at) as last_at')
            ->where('name', ProductEvent::APP_USED)->where('occurred_at', '>=', $from->utc())->groupBy('user_id');

        $row = (array) DB::query()->fromSub($this->people($persona)->where('created_at', '>=', $from->utc()), 'people')
            ->leftJoinSub($ready, 'ready', 'ready.user_id', '=', 'people.id')
            ->leftJoinSub($recorded, 'recorded', 'recorded.created_by', '=', 'people.id')
            ->leftJoinSub($used, 'used', 'used.user_id', '=', 'people.id')
            ->selectRaw('count(*) as signed_up, count(people.email_verified_at) as email_confirmed, count(ready.user_id) as workspace_ready, count(recorded.created_by) as first_transaction')
            ->selectRaw('count(*) filter (where '.Days::sql('used.last_at').' >= '.Days::sql('people.created_at').' + 7) as came_back', [Days::timezone(), Days::timezone()])
            ->first();

        return array_map(fn (string $key): array => ['key' => $key, 'count' => (int) $row[$key]], ['signed_up', 'email_confirmed', 'workspace_ready', 'first_transaction', 'came_back']);
    }

    /** @return list<array{key: string, people: int}> most used first */
    private function modules(?string $persona, CarbonImmutable $from): array
    {
        return array_values($this->uses(ProductEvent::MODULE_USED, $from, $persona)
            ->selectRaw("props->>'module' as key, count(distinct user_id) as people")
            ->whereRaw("props->>'module' in (select jsonb_array_elements_text(?::jsonb))", [json_encode(array_keys($this->modules->features()), JSON_THROW_ON_ERROR)])
            ->groupBy('key')->orderByDesc('people')->orderBy('key')
            ->get()->map(fn (object $row): array => ['key' => (string) $row->key, 'people' => (int) $row->people])->all());
    }

    /**
     * Of the people who joined in each of the last weeks with at least one whole week after it: how many used the app in
     * the first, second, third and fourth week after it.
     *
     * @return list<array{week_start: string, people: int, after: list<int|null>}> oldest first
     */
    private function retention(?string $persona, CarbonImmutable $today, int $weeks): array
    {
        $thisWeek = $today->startOfWeek(CarbonImmutable::MONDAY);
        $end = $thisWeek->subWeek();
        $first = $end->subWeeks($weeks);
        $joined = $this->people($persona)->where('created_at', '>=', $first->utc())->where('created_at', '<', $end->utc())
            ->select('id')->selectRaw("date_trunc('week', ".Days::sql('created_at').')::date as week', [Days::timezone()]);
        // Each person once for a week they were here in.
        $used = DB::table('product_events')->select('user_id')->selectRaw("date_trunc('week', ".Days::sql('occurred_at').')::date as week', [Days::timezone()])
            ->where('name', ProductEvent::APP_USED)->where('occurred_at', '>=', $first->utc())->distinct();

        $people = DB::query()->fromSub($joined, 'joined')->selectRaw('week, count(*) as people')->groupBy('week')->pluck('people', 'week');
        $back = [];
        foreach (DB::query()->fromSub($joined, 'joined')->joinSub($used, 'used', 'used.user_id', '=', 'joined.id')
            ->selectRaw('joined.week as joined, used.week as used, count(*) as people')->groupBy('joined.week', 'used.week')->get() as $row) {
            $back[$row->joined][$row->used] = (int) $row->people;
        }

        return array_map(function (int $week) use ($first, $thisWeek, $people, $back): array {
            $start = $first->addWeeks($week);
            $date = $start->toDateString();

            return [
                'week_start' => $date,
                'people' => (int) ($people[$date] ?? 0),
                'after' => array_map(
                    fn (int $after): ?int => $start->addWeeks($after)->lessThan($thisWeek) ? $back[$date][$start->addWeeks($after)->toDateString()] ?? 0 : null,
                    range(1, self::WEEKS_AFTER),
                ),
            ];
        }, range(0, $weeks - 1));
    }

    /** The events of a kind since a day, of the people who count. */
    private function uses(string $name, CarbonImmutable $from, ?string $persona): Builder
    {
        return ProductEvent::query()->toBase()->where('name', $name)->where('occurred_at', '>=', $from->utc())
            ->whereIn('user_id', $this->people($persona)->select('id'));
    }

    private function people(?string $persona): Builder
    {
        // A closed workspace still says what somebody came for.
        return User::withTrashed()->whereNull('purged_at')
            ->when($persona !== null, fn ($query) => $query->whereIn('id', Workspace::withTrashed()->where('persona', $persona)->select('owner_id')))
            ->toBase();
    }
}
