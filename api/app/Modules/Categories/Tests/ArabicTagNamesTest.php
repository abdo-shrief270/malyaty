<?php

use App\Modules\Categories\Actions\SaveTag;
use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Testing\Tenants;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->client = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace);
});

it('takes names that look the same for the same tag and shows the name as typed', function (string $first, string $second) {
    ($this->client)()->postJson('/api/v1/tags', ['name' => $first])->assertCreated()->assertContract()->assertJsonPath('data.name', $first);

    ($this->client)()->postJson('/api/v1/tags', ['name' => $second])->assertValidationFailed(['name'])->assertContract();
    ($this->client)()->getJson('/api/v1/tags?filter[name]='.urlencode($second))->assertOk()->assertContract()->assertJsonPath('data.*.name', [$first]);
})->with([
    'alef with hamza' => ['أحمد', 'احمد'],
    'alef with hamza below' => ['إيجار', 'ايجار'],
    'alef with madda' => ['آثاث', 'اثاث'],
    'alef wasla' => ["\u{0671}لبيت", 'البيت'],
    'alef and a separate hamza mark' => ["ا\u{0654}حمد", 'أحمد'],
    'alef maqsura' => ['مستشفى', 'مستشفي'],
    'teh marbuta' => ['رحلة', 'رحله'],
    'tashkeel' => ['سَفَرٌ', 'سفر'],
    'tatweel' => ['سـفـر', 'سفر'],
    'Arabic-Indic digits' => ['صيف ٢٠٢٦', 'صيف 2026'],
    'Persian digits' => ['صيف ۲۰۲۶', 'صيف 2026'],
    'letters in their presentation form' => ["\u{FEFB}زم", 'لازم'],
    'full-width letters' => ['ＡＢＣ', 'abc'],
    'a zero-width space inside' => ["سف\u{200B}ر", 'سفر'],
    'a zero-width non-joiner inside' => ["سف\u{200C}ر", 'سفر'],
    'a zero-width joiner inside' => ["سف\u{200D}ر", 'سفر'],
    'direction marks inside' => ["سف\u{200F}\u{200E}ر", 'سفر'],
    'a byte order mark inside' => ["سف\u{FEFF}ر", 'سفر'],
    'a heart with and without its variation mark' => ["\u{2764}\u{FE0F}", "\u{2764}"],
]);

it('keeps names apart that look different', function (string $first, string $second) {
    foreach ([$first, $second] as $name) {
        ($this->client)()->postJson('/api/v1/tags', ['name' => $name])->assertCreated()->assertJsonPath('data.name', $name);
    }
})->with([
    'a family and the people in it' => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", "\u{1F468}\u{1F469}\u{1F467}"],
    'a burning heart and its parts' => ["\u{2764}\u{FE0F}\u{200D}\u{1F525}", "\u{2764}\u{FE0F}\u{1F525}"],
    'hamza on waw' => ['مؤجل', 'موجل'],
    'other letters' => ['سفر', 'صفر'],
]);

it('refuses a name nothing is left of', function (string $name) {
    ($this->client)()->postJson('/api/v1/tags', ['name' => $name])->assertValidationFailed(['name'])->assertContract();

    expect(fn () => Tenants::within($this->workspace, fn () => app(SaveTag::class)->handle(null, $name)))->toThrow(ApiException::class)
        ->and(Tenants::within($this->workspace, fn () => Tag::query()->count()))->toBe(0);
})->with([
    'tatweel' => ['ــ'],
    'marks alone' => ["\u{064E}\u{0651}"],
    'invisible marks between spaces' => ["\u{200B} \u{2060} \u{200D}"],
    'a mark in its presentation form' => ["\u{FE76}"],
]);

it('has room for a name that grows when it is compared', function () {
    // One character that stands for eighteen.
    ($this->client)()->postJson('/api/v1/tags', ['name' => str_repeat("\u{FDFA}", 50)])->assertCreated()->assertContract();
});
