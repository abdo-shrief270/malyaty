<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** What is still open with a contact: the remaining amounts of its open and partly settled dues. */
final class ContactBalances
{
    private const string COLUMN = 'open_balance';

    /**
     * Reads the balance of every contact of a list with the list itself.
     *
     * @param  Builder<Contact>  $contacts
     */
    public static function load(Builder $contacts): void
    {
        $groups = Due::query()->outstanding()->whereColumn('dues.contact_id', 'contacts.id')
            ->groupBy('direction', 'currency')
            ->selectRaw('direction, currency, sum(amount - settled_amount) as remaining');

        // The amounts as text: a sum has no size in PostgreSQL, a number in JSON has one.
        $contacts->addSelect([self::COLUMN => DB::query()->fromSub($groups, 'open_dues')
            ->selectRaw('json_agg(json_build_array(direction, currency, remaining::text) order by currency)')]);
    }

    /**
     * @return array{receivable: list<Money>, payable: list<Money>} by the code of the currency
     */
    public static function of(Contact $contact): array
    {
        $loaded = array_key_exists(self::COLUMN, $contact->getAttributes())
            ? $contact->getAttribute(self::COLUMN)
            : tap(Contact::withTrashed()->select('contacts.id'), self::load(...))->whereKey($contact->id)->first()?->getAttribute(self::COLUMN);

        $receivable = $payable = [];
        foreach (is_string($loaded) ? json_decode($loaded, true, 4, JSON_THROW_ON_ERROR) : [] as [$direction, $currency, $remaining]) {
            $money = Money::of((int) $remaining, $currency);
            $direction === Due::RECEIVABLE ? $receivable[] = $money : $payable[] = $money;
        }

        return ['receivable' => $receivable, 'payable' => $payable];
    }
}
