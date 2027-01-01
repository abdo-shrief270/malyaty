<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Models\Due;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Name;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Notifications\Support\Reminder;
use App\Modules\Notifications\Support\Said;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/** What is told about invoices, to whoever may change them. */
final class InvoiceNotifications
{
    public const string LATE = 'invoice.late';

    public const string PAID = 'invoice.paid';

    /**
     * @return list<NotificationType<Invoice>>
     */
    public static function types(): array
    {
        $type = fn (string $key, \Closure $say, \Closure $isFor, ?Reminder $reminder = null): NotificationType => new NotificationType(
            key: $key,
            group: 'invoices',
            texts: 'invoicing::notifications',
            subject: 'invoice',
            permission: 'invoicing.view',
            load: fn (array $ids) => Invoice::query()->with(['contact', 'due' => self::withWaiting(...)])->whereKey($ids)->get(),
            say: $say,
            isFor: fn (Invoice $invoice, string $on, string $today, User $user): bool => $isFor($invoice, $on, $today) && Gate::forUser($user)->allows('update', $invoice),
            module: 'invoicing',
            alsoNeeds: ['invoicing.update'],
            reminder: $reminder,
            order: 30,
        );

        return [
            $type(self::LATE, self::late(...), fn (Invoice $invoice, string $on, string $today): bool => $invoice->due_on === $on
                && $invoice->isOverdue($today) && self::isUnpaid($invoice), Reminder::after(self::overdue(...))),
            $type(self::PAID, self::paid(...), fn (Invoice $invoice): bool => $invoice->status === Invoice::PAID),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function overdue(string $from, string $to): array
    {
        return Invoice::query()->whereIn('status', Invoice::UNPAID)->whereBetween('due_on', [$from, $to])->with(['due' => self::withWaiting(...)])->get()
            ->filter(self::isUnpaid(...))->mapWithKeys(fn (Invoice $invoice): array => [$invoice->id => (string) $invoice->due_on])->all();
    }

    /** A payment that is recorded and waits is no reason to remind the client. */
    private static function isUnpaid(Invoice $invoice): bool
    {
        return $invoice->due?->unpaid()->isPositive() ?? true;
    }

    /**
     * @param  Relation<Due, Invoice, *>  $due
     */
    private static function withWaiting(Relation $due): void
    {
        $due->getQuery()->withWaiting();
    }

    private static function late(Invoice $invoice, string $on, string $day): Said
    {
        return self::said($invoice, 'late', __('invoicing::notifications.was_due', ['name' => Name::in($invoice->contact->name), 'when' => Days::say($on, $day)]), Said::ATTENTION);
    }

    private static function paid(Invoice $invoice): Said
    {
        return self::said($invoice, 'paid', $invoice->contact->name, Said::POSITIVE);
    }

    private static function said(Invoice $invoice, string $key, string $body, string $tone): Said
    {
        $isUnpaid = in_array($invoice->status, Invoice::UNPAID, true);

        return new Said(
            __("invoicing::notifications.{$key}", ['number' => Name::in((string) $invoice->number)]),
            __('invoicing::notifications.name', ['number' => Name::in((string) $invoice->number), 'name' => Name::in($invoice->contact->name)]),
            'file-text',
            $body,
            $isUnpaid && $invoice->due !== null ? $invoice->due->unpaid() : $invoice->total,
            ['kind' => 'invoice', 'id' => $invoice->id],
            $tone,
        );
    }
}
