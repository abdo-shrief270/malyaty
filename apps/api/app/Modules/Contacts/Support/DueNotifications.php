<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Models\Due;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Name;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Notifications\Support\Reminder;
use App\Modules\Notifications\Support\Said;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\Gate;

/** What is told about money owed, in both directions, to whoever may settle it. Invoicing speaks for the dues of invoices. */
final class DueNotifications
{
    private const string INVOICE = 'invoice';

    /**
     * @return list<NotificationType<Due>>
     */
    public static function types(): array
    {
        $type = fn (string $key, \Closure $isItsTime, Reminder $reminder): NotificationType => new NotificationType(
            key: $key,
            group: 'dues',
            texts: 'contacts::notifications',
            subject: 'due',
            permission: 'dues.view',
            load: fn (array $ids) => Due::query()->withWaiting()->with('contact')->whereKey($ids)->get(),
            say: self::say(...),
            isFor: fn (Due $due, string $on, string $today, User $user): bool => $due->due_on === $on && $isItsTime($on, $today)
                && $due->origin_type !== self::INVOICE && $due->unpaid()->isPositive()
                && Gate::forUser($user)->allows('update', $due) && Gate::forUser($user)->allows('create', Transaction::class),
            alsoNeeds: ['dues.update', 'transactions.create'],
            reminder: $reminder,
            order: 20,
        );

        return [
            $type('due.soon', fn (string $on, string $today): bool => $on >= $today, Reminder::before(fn (string $from, string $to): array => self::open($from, $to, true))),
            $type('due.late', fn (string $on, string $today): bool => $on < $today, Reminder::after(fn (string $from, string $to): array => self::open($from, $to, false))),
        ];
    }

    /**
     * Those of invoices only among the ones that come, for the summary by email: late ones are there as invoices.
     *
     * @return array<string, string>
     */
    private static function open(string $from, string $to, bool $withInvoices): array
    {
        return Due::query()->withWaiting()->outstanding()->whereBetween('due_on', [$from, $to])->get()
            ->filter(fn (Due $due): bool => $due->unpaid()->isPositive() && ($withInvoices || $due->origin_type !== self::INVOICE))
            ->mapWithKeys(fn (Due $due): array => [$due->id => (string) $due->due_on])->all();
    }

    private static function say(Due $due, string $on, string $day): Said
    {
        $isLate = $on < $day;

        return new Said(
            __("contacts::notifications.{$due->direction}.".($isLate ? 'late' : 'soon'), ['name' => Name::in($due->contact->name), 'when' => Days::say($on, $day)]),
            $due->contact->name,
            'hand-coins',
            $due->title,
            $due->isOutstanding() ? $due->unpaid() : $due->amount,
            ['kind' => 'due', 'id' => $due->id],
            $isLate ? Said::ATTENTION : Said::NEUTRAL,
        );
    }
}
