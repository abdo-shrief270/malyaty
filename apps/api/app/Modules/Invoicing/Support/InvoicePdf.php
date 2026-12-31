<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceItem;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Pdf\PdfRenderer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** The PDF of an invoice as it is now. None is kept: an issued one does not change but for what is paid of it. */
final class InvoicePdf
{
    private const string TEMPLATE = __DIR__.'/../resources/pdf/invoice.typ';

    public function __construct(private readonly PdfRenderer $pdf) {}

    public function render(Invoice $invoice): string
    {
        $logo = $this->logo();

        return $this->pdf->render(self::TEMPLATE, [...self::data($invoice), 'logo' => array_key_first($logo)], $logo);
    }

    /** Whether a picture can be on an invoice: one that is broken would keep every PDF from being made. */
    public function takesLogo(string $picture, string $extension): bool
    {
        $name = "logo.{$extension}";
        try {
            $this->pdf->render(self::TEMPLATE, [...self::data(self::sample()), 'logo' => $name], [$name => $picture]);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** Safe in a header and on every system. */
    public static function fileName(Invoice $invoice): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoice->isDraft() ? 'draft' : (string) $invoice->number), '-.');

        return ($name === '' ? 'invoice' : $name).'.pdf';
    }

    /**
     * What the template prints. All of it is text and nothing of it is a template.
     *
     * @return array<string, mixed>
     */
    public static function data(Invoice $invoice): array
    {
        $language = $invoice->language;
        $label = fn (string $key): string => (string) __("invoicing::invoice.{$key}", locale: $language);
        $number = fn (Money $money): string => Display::number($money->amount, $money->currency);
        [$sender, $client] = [Parties::sender($invoice), Parties::client($invoice)];
        $paid = $invoice->due?->settled;
        // A cancelled one asks for nothing, and has nothing paid.
        $isPaid = $paid !== null && $paid->isPositive();

        return [
            'language' => $language,
            'title' => $label('title'),
            'number' => Display::lines($invoice->number)[0] ?? null,
            'stamp' => match ($invoice->status) {
                Invoice::DRAFT => $label('draft'),
                Invoice::VOID => $label('cancelled'),
                default => null,
            },
            'is_void' => $invoice->status === Invoice::VOID,
            'initial' => mb_strtoupper(mb_substr(trim($sender['name']), 0, 1)),
            'sender' => ['name' => Display::lines($sender['name']), 'lines' => [...Display::lines($sender['tagline']), ...Display::lines($sender['address'])]],
            'client' => ['name' => Display::lines($client['name']), 'lines' => [...Display::lines($client['email']), ...Display::lines($client['phone'])]],
            'dates' => array_values(array_filter([
                $invoice->issued_on === null ? null : [$label('date'), Display::day($invoice->issued_on, $language)],
                $invoice->due_on === null ? null : [$label('pay_by'), Display::day($invoice->due_on, $language)],
            ])),
            'items' => array_values($invoice->items->map(fn (InvoiceItem $item): array => [
                'title' => Display::lines(Str::before($item->description, "\n")),
                'lines' => Display::lines(Str::after("{$item->description}\n", "\n")),
                'quantity' => $item->shortQuantity(),
                'price' => Display::number($item->unit_amount, $invoice->currency),
                'amount' => Display::number($item->amount, $invoice->currency),
            ])->all()),
            'sums' => array_values(array_filter([
                $invoice->discount->isPositive() ? [$label('subtotal'), $number($invoice->subtotal)] : null,
                $invoice->discount->isPositive() ? [$label('discount'), '-'.$number($invoice->discount)] : null,
                $isPaid ? [$label('total'), $number($invoice->total)] : null,
                $isPaid ? [$label('paid'), '-'.$number($paid)] : null,
            ])),
            'to_pay' => ['label' => $label('to_pay'), 'number' => $number($isPaid ? $invoice->total->minus($paid) : $invoice->total), 'currency' => Display::currency($invoice->currency, $language)],
            'payment_details' => Display::lines($sender['payment_details']),
            'notes' => Display::lines($invoice->notes),
            'labels' => ['to' => $label('to'), 'for' => $label('for'), 'quantity' => $label('quantity'), 'price' => $label('price'), 'total' => $label('total'), 'how_to_pay' => $label('how_to_pay'), 'notes' => $label('notes')],
        ];
    }

    /**
     * The logo of now, also on an older invoice.
     *
     * @return array<string, string> by its name for the template, empty without one
     */
    private function logo(): array
    {
        $logo = InvoiceSettings::current()->logo;
        $picture = $logo === null ? null : Storage::disk($logo->disk)->get($logo->path);
        if ($logo !== null && $picture === null) {
            // A lost file must not keep somebody from their invoice.
            report(new RuntimeException("The logo [{$logo->id}] is missing on the disk [{$logo->disk}]."));
        }

        return $logo === null || $picture === null ? [] : [($logo->mime === 'image/png' ? 'logo.png' : 'logo.jpg') => $picture];
    }

    private static function sample(): Invoice
    {
        $zero = Money::zero('USD');
        $invoice = new Invoice(['language' => 'en', 'currency' => 'USD', 'subtotal' => $zero, 'discount' => $zero, 'total' => $zero,
            'sender' => ['name' => 'X', 'tagline' => null, 'address' => null, 'payment_details' => null], 'client' => ['name' => 'X', 'email' => null, 'phone' => null]]);

        return $invoice->setRelation('items', $invoice->newCollection());
    }
}
