<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceSettings;

/** Who asks for the money and who pays: what an issued invoice kept, or what a draft would keep now. */
final class Parties
{
    /**
     * @return array{name: string, tagline: string|null, address: string|null, payment_details: string|null}
     */
    public static function sender(Invoice $invoice): array
    {
        return $invoice->sender ?? self::senderNow(InvoiceSettings::current());
    }

    /**
     * @return array{name: string, email: string|null, phone: string|null}
     */
    public static function client(Invoice $invoice): array
    {
        return $invoice->client ?? self::clientNow($invoice->contact);
    }

    /**
     * @return array{name: string, tagline: string|null, address: string|null, payment_details: string|null}
     */
    public static function senderNow(InvoiceSettings $settings): array
    {
        return ['name' => $settings->senderName(), 'tagline' => $settings->tagline, 'address' => $settings->address, 'payment_details' => $settings->payment_details];
    }

    /**
     * @return array{name: string, email: string|null, phone: string|null}
     */
    public static function clientNow(Contact $contact): array
    {
        return ['name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone];
    }
}
