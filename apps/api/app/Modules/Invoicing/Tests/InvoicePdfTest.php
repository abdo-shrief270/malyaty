<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\Display;
use App\Modules\Invoicing\Support\InvoicePdf;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

/** Typed lines as they read, and an amount without its marks of direction. */
function plain(mixed $value): mixed
{
    return match (true) {
        is_array($value) && isset($value['runs']) => implode($value['runs']),
        is_array($value) => array_map(plain(...), $value),
        default => is_string($value) ? preg_replace('/[\x{2066}-\x{2069}]/u', '', $value) : $value,
    };
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-31 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'name' => 'عمر حسن']);
    Features::enable($this->workspace, 'projects', 'invoicing');
    $this->contact = contactOf($this->workspace, 'النور للتجارة', ['email' => 'pay@nile.example', 'phone' => '+20 100 123 4567']);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->data = fn (string $id): array => plain(Tenants::within($this->workspace, fn () => InvoicePdf::data(Invoice::query()->findOrFail($id))));
});

it('makes a PDF of any invoice', function (string $language) {
    $draft = invoiceOf($this->workspace, ['contact_id' => $this->contact->id, 'language' => $language, 'number' => "a/../\"; x=ف\u{202E}7"]);
    $pdf = ($this->client)()->get("/api/v1/invoices/{$draft->id}/pdf")->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and($pdf->headers->get('Content-Disposition'))->toBe('inline; filename="draft.pdf"')->and($pdf->getContent())->toStartWith('%PDF-')->toContain('Cairo');
    ($this->client)()->postJson("/api/v1/invoices/{$draft->id}/issue")->assertOk();
    expect(($this->client)()->get("/api/v1/invoices/{$draft->id}/pdf")->assertOk()->headers->get('Content-Disposition'))->toBe('inline; filename="a-..-x-7.pdf"');

    // Whatever is typed is text, and the longest of everything still makes one.
    $worst = str_repeat('#panic("x")*_$<>', 31);
    $items = [['description' => mb_substr($worst, 0, 249)."\n".str_repeat('ا', 250), 'unit_amount' => Money::of(1, 'EGP')]];
    $long = invoiceOf($this->workspace, ['contact_id' => $this->contact->id, 'language' => $language, 'items' => $items, 'notes' => str_repeat("#x\n", 333)]);
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['business_name' => mb_substr($worst, 0, 100), 'address' => str_repeat("a\n", 249), 'payment_details' => str_repeat("(1\n", 333)])->assertOk();
    expect(($this->client)()->get("/api/v1/invoices/{$long->id}/pdf")->assertOk()->getContent())->toStartWith('%PDF-');
})->with(['ar', 'en']);

it('prints what the invoice says', function () {
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['tagline' => 'تصميم', 'address' => "القاهرة\n+20 2 1234", 'payment_details' => 'بنك'])->assertOk();
    $id = ($this->client)()->postJson('/api/v1/invoices', ['contact_id' => $this->contact->id, 'language' => 'ar', 'discount' => money(50), 'notes' => 'شكراً', 'items' => [['description' => "تصميم\nالدفعة الثانية", 'quantity' => '12.5', 'unit_amount' => money(40000)]]])->assertCreated()->json('data.id');
    $draft = ($this->data)($id);
    expect($draft)->toMatchArray(['title' => 'فاتورة', 'number' => null, 'stamp' => 'مسودة', 'is_void' => false, 'initial' => 'ع', 'dates' => [], 'sums' => [['المجموع', '5,000'], ['الخصم', '-0.50']], 'to_pay' => ['label' => 'المطلوب دفعه', 'number' => '4,999.50', 'currency' => 'ج.م'],
        'sender' => ['name' => ['عمر حسن'], 'lines' => ['تصميم', 'القاهرة', '+20 2 1234']], 'client' => ['name' => ['النور للتجارة'], 'lines' => ['pay@nile.example', '+20 100 123 4567']],
        'items' => [['title' => ['تصميم'], 'lines' => ['الدفعة الثانية'], 'quantity' => '12.50', 'price' => '400', 'amount' => '5,000']], 'payment_details' => ['بنك'], 'notes' => ['شكراً']]);

    ($this->client)()->postJson("/api/v1/invoices/{$id}/issue")->assertOk();
    expect(($this->data)($id))->toMatchArray(['number' => 'INV-0001', 'stamp' => null, 'dates' => [['التاريخ', '31 ديسمبر 2026'], ['يُرجى الدفع قبل', '14 يناير 2027']]]);
    $payment = ($this->client)()->postJson("/api/v1/invoices/{$id}/pay", ['account_id' => Accounts::make($this->workspace)->id, 'amount' => money(99950)])->assertCreated()->json('data.payments.0.transaction_id');
    $paid = ($this->data)($id);
    expect(array_slice($paid['sums'], 2))->toBe([['الإجمالي', '4,999.50'], ['المدفوع', '-999.50']])->and($paid['to_pay']['number'])->toBe('4,000');
    ($this->client)()->postJson("/api/v1/transactions/{$payment}/void", ['reason' => 'x'])->assertOk();
    ($this->client)()->postJson("/api/v1/invoices/{$id}/void")->assertOk();
    expect(($this->data)($id))->toMatchArray(['stamp' => 'ملغاة', 'is_void' => true]);
});

it('writes amounts and days as the app does', function () {
    $of = fn (int $amount, string $currency, string $language) => plain(Display::money(Money::of($amount, $currency), $language));
    expect($of(2000000, 'EGP', 'en'))->toBe('EGP 20,000')->and($of(2000000, 'EGP', 'ar'))->toBe('20,000 ج.م')->and($of(123456789, 'EGP', 'en'))->toBe('EGP 1,234,567.89')->and($of(5, 'KWD', 'en'))->toBe('KWD 0.005')
        ->and($of(1500, 'JPY', 'en'))->toBe('JPY 1,500')->and($of(-100050, 'USD', 'en'))->toBe('USD -1,000.50')->and(Display::money(Money::of(100, 'USD'), 'ar'))->toBe("1 \u{2066}US$\u{2069}")
        ->and(Display::day('2026-12-31', 'en'))->toBe('December 31, 2026')->and(Display::day('2027-01-04', 'ar'))->toBe('4 يناير 2027');
});

it('keeps the order of numbers and Latin words inside Arabic', function () {
    // [ ] around what is from left to right.
    $runs = fn (string $line): string => Display::lines($line)[0]['dir'].' '.implode(array_map(fn (string $run, int $index): string => $index % 2 === 1 ? "[{$run}]" : $run, Display::lines($line)[0]['runs'], array_keys(Display::lines($line)[0]['runs'])));
    expect($runs('أو بالمحفظة: 0100 000 0000'))->toBe('rtl أو بالمحفظة: [0100 000 0000]')->and($runs('عقد رقم AB-12/2026 بقيمة 1,500 USD (شامل Hosting).'))->toBe('rtl عقد رقم [AB-12/2026] بقيمة [1,500 USD] (شامل [Hosting]).')
        ->and($runs('شركة Nile Coffee (v2.0)، +20 100'))->toBe('rtl شركة [Nile Coffee (v2.0)]، [+20 100]')->and($runs('Nile شركة 5'))->toBe('ltr Nile شركة 5')->and($runs('1234 a-b'))->toBe('ltr [1234] [a-b]')
        ->and($runs("a\u{202E}b"))->toBe('ltr [ab]')->and(Display::lines(" \r\n\n"))->toBe([])->and(Display::lines(null))->toBe([]);
});

it('lets a client copy exactly what was typed', function () {
    $typed = ['IBAN EG380019000500000000263180002', 'MT84MALT011000012345MTLCAST001S', str_repeat('a', 52).'@x-y.example', 'https://pay.example/'.str_repeat('Ab-3', 11), 'آيبان: EG380019000500000000263180002', str_repeat('ا', 64)];
    expect(array_map(fn (array $line): string => implode($line['runs']), Display::lines(implode("\n", $typed))))->toBe($typed);
    // More than any page has room for goes on.
    expect(array_map(fn (array $line): string => implode($line['runs']), Display::lines('to '.str_repeat('x', 150))))->toBe(['to '.str_repeat('x', 64), str_repeat('x', 64), str_repeat('x', 22)]);

    // And nothing in the PDF stands for a character that nobody typed. Its fonts say which characters it has.
    $draft = invoiceOf($this->workspace, ['contact_id' => $this->contact->id, 'language' => 'ar', 'notes' => implode("\n", $typed)]);
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['payment_details' => implode("\n", $typed)])->assertOk();
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', (string) ($this->client)()->get("/api/v1/invoices/{$draft->id}/pdf")->assertOk()->getContent(), $streams);
    $fonts = implode(array_filter(array_map(fn (string $stream): string => (string) @gzuncompress($stream), $streams[1]), fn (string $stream): bool => str_contains($stream, 'beginbfchar')));
    expect($fonts)->toContain('<0040>')->not->toMatch('/<(00AD|200[B-F]|202[A-E]|206[0-9]|FEFF)>/i');
});
