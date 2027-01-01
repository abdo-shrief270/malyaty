<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Reports\Support\ByCategory;
use App\Modules\Reports\Support\Interval;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\Trend;
use App\Modules\Transactions\Models\Transaction;
use Carbon\CarbonImmutable;

/**
 * What an email says to the acting member, in the language of the moment. Null when there is nothing to say: then none is sent.
 *
 * @phpstan-type Row array{name: string, note: string|null, amount: string|null}
 * @phpstan-type Section array{title: string, rows: list<Row>, more: string|null}
 * @phpstan-type PeriodMoney array{title: string, note: string|null, in: string, out: string, rows: list<Row>}
 */
final class Summary
{
    private const int ROWS = 5;

    /** Of a long list only this many are read. */
    private const int READ = 100;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly NotificationTypes $types,
        private readonly Telling $telling,
        private readonly Trend $trend,
        private readonly ByCategory $byCategory,
    ) {}

    /**
     * What came since the morning before and still concerns them, of the kinds they want by email.
     *
     * @return array{money: null, sections: list<Section>}|null
     */
    public function ofDay(User $user, string $day): ?array
    {
        $preferences = Preferences::of($user->id);
        $wanted = [];
        foreach ($this->types->told() as $type) {
            if ($preferences->email($type)) {
                $wanted[] = $type->key;
            }
        }
        $hour = (int) config('notifications.from_hour');
        $notifications = Notification::query()->unread()->where('user_id', $user->id)->whereIn('type', $wanted)
            ->where('created_at', '>=', Days::at(Days::plus($day, -1), $hour)->utc())->where('created_at', '<', Days::at($day, $hour)->utc())
            ->orderBy('id')->limit(self::READ)->get();

        $rows = [];
        foreach ($notifications as $notification) {
            $said = $this->telling->stillFor($notification, $user);
            if ($said !== null) {
                $rows[] = ['name' => $said->title, 'note' => $said->pushBody ?? $said->body, 'amount' => $said->amount === null ? null : Amounts::say($said->amount)];
            }
        }

        return $rows === [] ? null : ['money' => null, 'sections' => [self::section(null, $rows, 20)]];
    }

    /**
     * The week or the month that ended the day before.
     *
     * @return array{money: PeriodMoney|null, sections: list<Section>}|null
     */
    public function ofPeriod(User $user, string $kind, string $day): ?array
    {
        $first = CarbonImmutable::parse($day, 'UTC');
        $isWeek = $kind === StopLink::WEEKLY;
        $period = new Period(($isWeek ? $first->subDays(7) : $first->subMonthNoOverflow())->toDateString(), Days::plus($day, -1));
        $until = $isWeek ? Days::plus($day, 6) : $first->endOfMonth()->toDateString();

        $money = $this->context->can('reports.view') ? $this->money($period, $period->previous($day), $kind) : null;
        $sections = array_values(array_filter([$this->days($user, true, $day, $until, $day), $this->days($user, false, '1900-01-01', Days::plus($day, -1), $day)]));

        return $money === null && $sections === [] ? null : ['money' => $money, 'sections' => $sections];
    }

    /**
     * @return PeriodMoney|null null when nothing came in or went out
     */
    private function money(Period $period, Period $before, string $kind): ?array
    {
        $now = $this->trend->of($period, Interval::Month, new ReportFilters)['totals'];
        if ($now['income']->isZero() && $now['expense']->isZero()) {
            return null;
        }
        $spent = new ReportFilters(Transaction::EXPENSE);
        $then = $this->byCategory->of($before, $spent);
        $thenByCategory = [];
        foreach ($then['categories'] as $entry) {
            $thenByCategory[$entry['category']['id'] ?? ''] = $entry['amount'];
        }

        $rows = [];
        foreach (array_slice($this->byCategory->of($period, $spent)['categories'], 0, self::ROWS) as $entry) {
            $rows[] = [
                'name' => $entry['category']['name'] ?? __('notifications::mail.no_category'),
                'note' => self::compare($entry['amount'], $thenByCategory[$entry['category']['id'] ?? ''] ?? Money::zero($entry['amount']->currency), $kind),
                'amount' => Amounts::say($entry['amount']),
            ];
        }

        return [
            'title' => __("notifications::mail.{$kind}.period"),
            'note' => self::compare($now['expense'], $then['total'], $kind),
            'in' => Amounts::say($now['income'], $now['income']->isPositive() ? '+' : ''),
            'out' => Amounts::say($now['expense']),
            'rows' => $rows,
        ];
    }

    private static function compare(Money $now, Money $then, string $kind): ?string
    {
        $difference = $now->minus($then);
        if ($then->isZero()) {
            return null; // Nothing to compare with.
        }

        return __("notifications::mail.{$kind}.".match (true) {
            $difference->isZero() => 'same',
            $difference->isPositive() => 'more',
            default => 'less',
        }, ['amount' => Amounts::say($difference->absolute())]);
    }

    /**
     * What comes or is late, of every kind that is a day, as far as the member sees it. Whether they may act on it does not matter here.
     *
     * @return Section|null
     */
    private function days(User $user, bool $isBefore, string $from, string $to, string $today): ?array
    {
        $rows = [];
        foreach ($this->types->shown() as $type) {
            if ($type->reminder?->isBefore !== $isBefore) {
                continue;
            }
            // Of what is late the newest: what was given up long ago is not news each week.
            $days = $type->reminder->between($from, $to);
            $days = $isBefore ? array_slice($days, 0, self::READ, true) : array_slice($days, -self::READ, null, true);
            foreach ($type->load(array_map(strval(...), array_keys($days)), $user) as $id => $subject) {
                $said = $type->say($subject, $days[$id], $today);
                $rows[] = [$days[$id], ['name' => $said->name, 'note' => $isBefore && $days[$id] <= Days::plus($today, 1) ? ucfirst(Days::say($days[$id], $today)) : Days::date($days[$id], $today),
                    'amount' => $said->amount === null ? null : Amounts::say($said->amount)]];
            }
        }
        usort($rows, fn (array $one, array $other): int => $isBefore ? $one[0] <=> $other[0] : $other[0] <=> $one[0]);

        return $rows === [] ? null : self::section(__('notifications::mail.'.($isBefore ? 'coming' : 'late')), array_column($rows, 1), self::ROWS);
    }

    /**
     * @param  list<Row>  $rows
     * @return Section
     */
    private static function section(?string $title, array $rows, int $limit): array
    {
        $left = count($rows) - $limit;

        return ['title' => $title ?? '', 'rows' => array_slice($rows, 0, $limit), 'more' => $left > 0 ? trans_choice('notifications::mail.more', $left) : null];
    }
}
