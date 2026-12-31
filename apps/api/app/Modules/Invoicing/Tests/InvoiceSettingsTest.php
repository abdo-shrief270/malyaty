<?php

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->disk = Storage::fake(config('attachments.disk'));
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'locale' => 'ar']);
    Features::enable($this->workspace, 'projects', 'invoicing');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->put = fn (UploadedFile $file, $user = null) => ($this->client)($user)->put('/api/v1/invoice-settings/logo', ['file' => $file], ['Accept' => 'application/json']);
    $this->files = fn (): int => Tenants::within($this->workspace, fn () => Attachment::query()->count());
});

it('changes what is on every invoice', function () {
    $empty = ['business_name' => null, 'tagline' => null, 'address' => null, 'payment_details' => null, 'default_notes' => null, 'default_language' => 'ar', 'due_days' => 14, 'prefix' => 'INV-', 'next_number' => 1, 'digits' => 4, 'next_number_text' => 'INV-0001', 'logo' => null, 'can' => ['update' => true]];
    expect(($this->client)()->getJson('/api/v1/invoice-settings')->assertOk()->assertContract()->json('data'))->toBe($empty)->and(Tenants::within($this->workspace, fn () => InvoiceSettings::query()->count()))->toBe(0);

    $full = ['business_name' => 'Studio', 'tagline' => 'Design', 'address' => "Street 1\nCairo", 'payment_details' => 'Bank 123', 'default_notes' => 'Thanks', 'default_language' => 'en', 'due_days' => 0, 'prefix' => '2026/', 'next_number' => 13, 'digits' => 3];
    ($this->client)()->patchJson('/api/v1/invoice-settings', $full)->assertOk()->assertContract()->assertJsonPath('data', [...$full, 'next_number_text' => '2026/013', 'logo' => null, 'can' => ['update' => true]]);
    ($this->client)()->patchJson('/api/v1/invoice-settings', [])->assertOk();
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['prefix' => null, 'tagline' => ''])->assertOk()->assertJsonPath('data.prefix', '')->assertJsonPath('data.tagline', null)->assertJsonPath('data.address', "Street 1\nCairo");
    $settings = Tenants::within($this->workspace, fn () => InvoiceSettings::query()->sole());
    $log = logOf($this->workspace, $settings->id);
    expect($log)->toHaveCount(2)->and($log->toJson())->not->toContain('Bank 123')->not->toContain('Street')->toContain('payment_details');

    $contact = contactOf($this->workspace);
    ($this->client)()->postJson('/api/v1/invoices', ['contact_id' => $contact->id, 'items' => [['description' => 'x', 'unit_amount' => money(5)]]])->assertJsonPath('data.notes', 'Thanks')->assertJsonPath('data.language', 'en');
    ($this->client)()->postJson('/api/v1/invoices', ['contact_id' => $contact->id, 'notes' => null, 'items' => [['description' => 'x', 'unit_amount' => money(5)]]])->assertJsonPath('data.notes', null);
});

it('refuses bad settings', function (string $field, mixed $value) {
    ($this->client)()->patchJson('/api/v1/invoice-settings', [$field => $value])->assertValidationFailed([$field])->assertContract();
})->with([['business_name', str_repeat('x', 101)], ['business_name', "a\nb"], ['tagline', str_repeat('x', 151)], ['address', str_repeat('x', 501)], ['payment_details', str_repeat('x', 1001)], ['default_language', 'fr'], ['due_days', 366], ['due_days', -1], ['prefix', str_repeat('x', 21)], ['next_number', 0], ['next_number', 1_000_000_000], ['digits', 10], ['digits', null]]);

it('keeps one logo', function () {
    $first = ($this->put)(UploadedFile::fake()->image('logo.png', 300, 100))->assertOk()->assertContract()->json('data.logo');
    expect($first['mime'])->toBe('image/png')->and($first['attachable_type'])->toBe('invoice_settings');
    // A JPEG by its content, whatever it is called.
    $second = ($this->put)(UploadedFile::fake()->createWithContent('my logo.png', UploadedFile::fake()->image('x.jpg', 2000, 5)->getContent()))->assertOk()->assertContract()->json('data.logo');
    expect($second['mime'])->toBe('image/jpeg')->and(($this->files)())->toBe(1)->and($this->disk->allFiles())->toHaveCount(1);
    ($this->client)()->getJson('/api/v1/invoice-settings')->assertContract()->assertJsonPath('data.logo.id', $second['id']);

    $invoice = invoiceOf($this->workspace, ['contact_id' => contactOf($this->workspace)->id], isIssued: true);
    expect(($this->client)()->get("/api/v1/invoices/{$invoice->id}/pdf")->assertOk()->getContent())->toContain('/Subtype/Image');
    // A lost file keeps nobody from their invoice.
    $this->disk->delete($this->disk->allFiles());
    expect(($this->client)()->get("/api/v1/invoices/{$invoice->id}/pdf")->assertOk()->getContent())->toStartWith('%PDF-')->not->toContain('/Subtype/Image');

    ($this->client)()->deleteJson('/api/v1/invoice-settings/logo')->assertNoContent()->assertContract();
    ($this->client)()->deleteJson('/api/v1/invoice-settings/logo')->assertNoContent();
    expect(($this->files)())->toBe(0);
    // Deleted as an attachment it is off, too.
    $third = ($this->put)(UploadedFile::fake()->image('logo.png'))->assertOk()->json('data.logo.id');
    ($this->client)()->deleteJson("/api/v1/attachments/{$third}")->assertNoContent();
    ($this->client)()->getJson('/api/v1/invoice-settings')->assertOk()->assertJsonPath('data.logo', null);
});

it('refuses a logo that cannot be printed', function (Closure $file) {
    $good = ($this->put)(UploadedFile::fake()->image('logo.png'))->assertOk()->json('data.logo.id');
    ($this->put)($file())->assertValidationFailed(['file'])->assertContract();
    ($this->client)()->getJson('/api/v1/invoice-settings')->assertJsonPath('data.logo.id', $good);
})->with([
    'a GIF' => [fn () => UploadedFile::fake()->image('logo.gif')],
    'a text' => [fn () => UploadedFile::fake()->createWithContent('logo.png', 'x')],
    'too wide' => [fn () => UploadedFile::fake()->image('logo.png', 2001, 1)],
    'too large' => [fn () => UploadedFile::fake()->createWithContent('logo.png', UploadedFile::fake()->image('logo.png')->getContent().str_repeat('x', 1024 * 1024))],
    'cut off' => [fn () => UploadedFile::fake()->createWithContent('logo.png', substr(UploadedFile::fake()->image('logo.png', 100, 100)->getContent(), 0, 60))],
]);

it('lets each role do what it may', function () {
    ($this->put)(UploadedFile::fake()->image('logo.png'))->assertOk();
    foreach ([Tenants::member($this->workspace), Tenants::member($this->workspace, Role::VIEWER)] as $user) {
        ($this->client)($user)->getJson('/api/v1/invoice-settings')->assertOk()->assertContract()->assertJsonPath('data.can.update', false);
        ($this->client)($user)->patchJson('/api/v1/invoice-settings', ['due_days' => 1])->assertApiError(403, 'forbidden')->assertContract();
        ($this->put)(UploadedFile::fake()->image('logo.png'), $user)->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($user)->deleteJson('/api/v1/invoice-settings/logo')->assertApiError(403, 'forbidden')->assertContract();
    }
    $clerk = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['invoicing.view']));
    ($this->client)($clerk)->getJson('/api/v1/invoice-settings')->assertOk()->assertContract()->assertJsonPath('data.logo', null);

    $other = Tenants::workspace();
    Features::enable($other, 'projects', 'invoicing');
    Tenants::as($this, $other->owner, $other)->getJson('/api/v1/invoice-settings')->assertOk()->assertJsonPath('data.logo', null);
    expect(Tenants::within($other, fn () => Invoice::query()->count()))->toBe(0);
});
