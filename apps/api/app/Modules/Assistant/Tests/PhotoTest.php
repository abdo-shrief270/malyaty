<?php

use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Ai\Support\AiMonth;
use App\Modules\Assistant\Models\Conversation;
use App\Modules\Assistant\Models\Message;
use App\Modules\Assistant\Models\Photo;
use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Assistant\Support\PhotoFile;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Storage::fake('local');
    chatting($this);
    $this->expense = fn (array $with = []) => ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '45', 'description' => 'Metro Market', 'attach_photo' => true, ...$with];
});

/** An image as a file, white with a red corner at the top left, or drawn by the caller. */
function image(int $width = 40, int $height = 20, string $type = 'jpeg', ?Closure $draw = null): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
    $draw === null
        ? imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, intdiv($height, 2) - 1, (int) imagecolorallocate($image, 255, 0, 0))
        : $draw($image);
    ob_start();
    ('image'.$type)($image);

    return (string) ob_get_clean();
}

/** A JPEG with EXIF: how it has to be turned, and a word that says where it was taken. */
function taken(string $jpeg, int $orientation, bool $isIntel = true, string $where = 'GPS-30.0444N-31.2357E'): string
{
    [$short, $long] = $isIntel ? ['v', 'V'] : ['n', 'N'];
    $entry = fn (int $tag, int $kind, int $count, string $value): string => pack($short, $tag).pack($short, $kind).pack($long, $count).str_pad($value, 4, "\0");
    $tiff = ($isIntel ? 'II' : 'MM').pack($short, 42).pack($long, 8).pack($short, 2)
        .$entry(0x010E, 2, strlen($where), pack($long, 38)).$entry(0x0112, 3, 1, pack($short, $orientation)).pack($long, 0).$where;
    $segment = "Exif\0\0".$tiff;

    return "\xFF\xD8\xFF\xE1".pack('n', strlen($segment) + 2).$segment.substr($jpeg, 2);
}

function photo(?string $content = null, string $name = 'IMG_1.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content ?? image());
}

/** A JPEG whose last round of drawing comes this many times more. */
function rounds(int $more): string
{
    $jpeg = substr(image(draw: fn (GdImage $image) => imageinterlace($image, true)), 0, -2);

    return $jpeg.str_repeat(substr($jpeg, (int) strrpos($jpeg, "\xFF\xC4")), $more)."\xFF\xD9";
}

/** Only the header of a PNG. The size stands there, so the pixels are never unpacked. */
function png(int $width, int $height): string
{
    $header = 'IHDR'.pack('NN', $width, $height)."\x08\x02\x00\x00\x00";

    return "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header));
}

/** @return TestResponse<Response> */
function send(object $test, array $fields, ?string $chat = null, array $headers = []): TestResponse
{
    return api($test)->post('/api/v1/assistant/conversations'.($chat === null ? '' : "/{$chat}/messages"), $fields, ['Accept' => 'application/json', ...$headers]);
}

function photosOf(object $test): int
{
    return Tenants::within($test->workspace, fn () => Photo::query()->count());
}

function colorAt(string $jpeg, float $x, float $y): string
{
    $image = imagecreatefromstring($jpeg);
    ['red' => $red, 'green' => $green] = imagecolorsforindex($image, imagecolorat($image, (int) ($x * imagesx($image)), (int) ($y * imagesy($image))));

    return $red > 200 && $green < 80 ? 'red' : ($red > 200 && $green > 200 ? 'white' : 'other');
}

it('shows Claude a photo and attaches it to what is saved from it', function () {
    $this->claude->calls('record_transaction', ($this->expense)(['photo_message_id' => 'said by Claude']));

    $chat = send($this, ['text' => 'Lunch', 'photo' => photo()])->assertCreated()->assertContract()->json('data');
    [$mine, $answer] = $chat['messages'];
    [$context, $image, $text] = $this->claude->requests[0]['messages'][0]['content'];
    $kept = Tenants::within($this->workspace, fn () => Photo::query()->sole());

    expect($mine)->toMatchArray(['content' => 'Lunch', 'has_photo' => true])->and($answer['has_photo'])->toBeFalse()
        ->and($context['text'])->toContain('<app_context>')
        ->and($image)->toBe(['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($kept->bytes)]])
        ->and($text)->toBe(['type' => 'text', 'text' => 'Lunch'])
        ->and(rows($answer['actions'][0]['card']))->toMatchArray(['For' => 'Metro Market', 'Photo' => 'Attached'])
        // Tried and taken back: nothing is left of it, on the disk neither.
        ->and(transactionsOf($this))->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);

    confirm($this, $answer['actions'][0]['id'])->assertOk()->assertContract();

    $saved = Tenants::within($this->workspace, fn () => [Transaction::query()->sole(), Attachment::query()->sole()]);
    expect($saved[1])->toMatchArray(['attachable_type' => 'transaction', 'attachable_id' => $saved[0]->id, 'kind' => 'receipt', 'mime' => 'image/jpeg', 'uploaded_by' => $this->owner->id])
        ->and(Storage::disk('local')->allFiles())->toBe([$saved[1]->path])
        ->and(Storage::disk('local')->get($saved[1]->path))->toBe($kept->bytes);
});

it('puts no file on the disk before the tap', function () {
    $this->claude->calls('record_transaction', ($this->expense)());
    // Whoever asks for this one gets an error.
    config(['attachments.disk' => 'nowhere']);
    $action = send($this, ['photo' => photo()])->assertCreated()->json('data.messages.1.actions.0');
    expect(rows($action['card'])['Photo'])->toBe('Attached');

    confirm($this, $action['id'])->assertApiError(503, 'service_unavailable');
    expect(actionStatus($this, $action['id']))->toBe('proposed')->and(transactionsOf($this))->toBe(0);

    config(['attachments.disk' => 'local']);
    confirm($this, $action['id'])->assertOk();
    expect(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('leaves no file of a card that is dismissed', function () {
    $this->claude->calls('record_transaction', ($this->expense)());
    $id = send($this, ['photo' => photo()])->json('data.messages.1.actions.0.id');

    api($this)->postJson("/api/v1/assistant/actions/{$id}/dismiss")->assertOk();

    expect(Storage::disk('local')->allFiles())->toBe([])->and(Tenants::within($this->workspace, fn () => Attachment::query()->count()))->toBe(0);
});

it('takes a photo without words', function (string $language, string $title) {
    $this->claude->says('What is it?');

    $chat = send($this, ['text' => '', 'photo' => photo()], headers: ['Accept-Language' => $language])->assertCreated()->assertContract()->json('data');

    expect($chat['title'])->toBe($title)->and($chat['messages'][0])->toMatchArray(['content' => '', 'has_photo' => true])
        ->and(array_column($this->claude->requests[0]['messages'][0]['content'], 'type'))->toBe(['text', 'image']);
})->with([['en', 'Photo'], ['ar', 'صورة']]);

it('gives the photo to the member and to nobody else', function () {
    $this->claude->says('Nice');
    [$mine, $answer] = send($this, ['photo' => photo()])->json('data.messages');
    $path = "/api/v1/assistant/messages/{$mine['id']}/photo";

    $response = api($this)->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(getimagesizefromstring((string) $response->getContent()))->toMatchArray([0 => 40, 1 => 20])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    api($this)->getJson("/api/v1/assistant/messages/{$answer['id']}/photo")->assertNotFound()->assertContract();
    api($this, Tenants::member($this->workspace, Role::ADMIN))->getJson($path)->assertNotFound();
    api($this, in: Tenants::workspace($this->owner))->getJson($path)->assertNotFound();
    api($this, Tenants::workspace()->owner)->getJson($path)->assertForbidden();
});

it('takes only a photo, by what it is and not by what it is called', function (Closure $file, string $says = 'cannot be read as a photo') {
    expect(send($this, ['text' => 'Hi', 'photo' => $file()])->assertValidationFailed(['photo'])->assertContract()->json('error.details.fields.photo.0'))->toContain($says);

    expect($this->claude->requests)->toBe([])->and(photosOf($this))->toBe(0);
})->with([
    'text' => [fn () => photo('Not a photo')],
    'a PDF' => [fn () => photo("%PDF-1.4\n")],
    'a GIF' => [fn () => photo(image(type: 'gif'))],
    'only the beginning of one' => [fn () => photo(substr(image(), 0, 30))],
    'too big' => [fn () => photo(image().str_repeat('x', 5 * 1024 * 1024)), 'is 5 MB'],
    'nothing' => [fn () => photo('')],
    'words' => [fn () => 'photo', 'file'],
    'too many pixels' => [fn () => photo(png(2829, 2829)), 'too many pixels'],
    'a JPEG that is drawn over and over' => [fn () => photo(rounds(101))],
]);

it('needs words or a photo', function () {
    send($this, ['text' => ' '])->assertValidationFailed(['text']);
    send($this, ['text' => str_repeat('a', 2001), 'photo' => photo()])->assertValidationFailed(['text']);
});

it('keeps nothing of a photo but what can be seen', function () {
    $this->claude->says('Nice');
    $sent = taken(image(3000, 1000), 6);
    expect($sent)->toContain('GPS-30');

    send($this, ['photo' => photo($sent)])->assertCreated();

    $kept = Tenants::within($this->workspace, fn () => Photo::query()->sole()->bytes);
    expect($kept)->not->toContain('GPS-30')->not->toContain('Exif')->not->toContain('IMG_1')
        ->and(getimagesizefromstring($kept))->toMatchArray([0 => 667, 1 => 2000])
        ->and(json_encode([AiJob::query()->get(), DB::table('activity_log')->get()]))->not->toContain(substr(base64_encode($kept), 0, 40))->not->toContain('IMG_1');
});

it('turns a photo the right way up', function (int $orientation, int $x, int $y) {
    // The red corner lies where the sensor saw what belongs at the top left.
    $stored = image(40, 20, draw: fn (GdImage $image) => imagefilledrectangle($image, 20 * $x, 10 * $y, 20 * $x + 19, 10 * $y + 9, (int) imagecolorallocate($image, 255, 0, 0)));

    foreach ([true, false] as $isIntel) {
        $file = tempnam(sys_get_temp_dir(), 'photo');
        file_put_contents($file, taken($stored, $orientation, $isIntel));
        $clean = PhotoFile::clean($file);
        unlink($file);

        expect(array_slice((array) getimagesizefromstring($clean), 0, 2))->toBe($orientation >= 5 ? [20, 40] : [40, 20])
            ->and([colorAt($clean, .25, .25), colorAt($clean, .75, .25), colorAt($clean, .25, .75), colorAt($clean, .75, .75)])->toBe(['red', 'white', 'white', 'white']);
    }
})->with([[1, 0, 0], [2, 1, 0], [3, 1, 1], [4, 0, 1], [5, 0, 0], [6, 0, 1], [7, 1, 1], [8, 1, 0]]);

it('reads PNG and WebP, puts white behind them, and survives EXIF that lies', function () {
    $clean = function (string $content): string {
        $file = tempnam(sys_get_temp_dir(), 'photo');
        file_put_contents($file, $content);

        try {
            return PhotoFile::clean($file);
        } finally {
            unlink($file);
        }
    };
    $clear = function (GdImage $image): void {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    };

    foreach (['png', 'webp'] as $type) {
        expect(colorAt($clean(image(type: $type, draw: $clear)), .5, .5))->toBe('white')->and(colorAt($clean(image(type: $type)), .2, .2))->toBe('red');
    }
    foreach (["Exif\0\0", "Exif\0\0II*\0\xFF\xFF\xFF\xFF", "Exif\0\0MM\0*\0\0\0\x08\xFF\xFF"] as $exif) {
        expect(getimagesizefromstring($clean("\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr(image(), 2))))->toMatchArray([0 => 40, 1 => 20]);
    }
    expect(fn () => $clean(substr(image(), 0, 4)))->toThrow(ApiException::class);
});

it('reads a JPEG that is drawn in rounds, as the web does it', function () {
    $this->claude->says('Nice');
    send($this, ['photo' => photo(rounds(20))])->assertCreated();
});

it('sends only the newest photo again', function () {
    $this->claude->says('One')->says('Two')->says('Three');
    $id = send($this, ['photo' => photo()])->json('data.id');
    send($this, ['text' => 'And this', 'photo' => photo(image(60, 60))], $id)->assertOk()->assertContract()
        ->assertJsonPath('data.messages.*.has_photo', [true, false, true, false]);
    send($this, ['text' => 'Well?'], $id)->assertOk();

    [$first, , $second, , $last] = $this->claude->requests[2]['messages'];
    expect($first['content'])->toBe('[The user sent a photo here. It is not shown to you again.]')
        ->and(array_column($second['content'], 'type'))->toBe(['image', 'text'])
        ->and(getimagesizefromstring((string) base64_decode($second['content'][0]['source']['data'])))->toMatchArray([0 => 60])
        ->and(array_column($last['content'], 'type'))->toBe(['text', 'text'])
        ->and($this->claude->requests[1]['messages'][0]['content'])->toBeString();
});

it('attaches the photo a card was made from, also when it is corrected after another one came', function () {
    $photos = fn () => Tenants::within($this->workspace, fn () => ProposedAction::query()->orderBy('id')->get()->map(fn (ProposedAction $action) => $action->input['photo_message_id'] ?? null)->all());
    $this->claude->calls('record_transaction', ($this->expense)())->calls('record_transaction', ($this->expense)(['amount' => '60']));
    $chat = send($this, ['photo' => photo()])->json('data');
    $first = $chat['messages'][0]['id'];
    $second = send($this, ['photo' => photo(image(60, 60))], $chat['id'])->json('data.messages.2.id');
    expect($photos())->toBe([$first, $second]);

    $this->claude->calls('record_transaction', ($this->expense)(['amount' => '46', 'replaces' => $chat['messages'][1]['actions'][0]['id']]));
    send($this, ['text' => 'The first was 46'], $chat['id'])->assertOk();
    $this->claude->calls('record_transaction', ($this->expense)(['amount' => '61']));
    send($this, ['text' => 'And once more the last, 61'], $chat['id'])->assertOk();

    expect($photos())->toBe([$first, $second, $first, $second])
        ->and(json_encode($this->claude->requests))->not->toContain('photo_message_id');
});

it('attaches nothing when there is no photo or Claude does not ask for it', function () {
    $this->claude->calls('record_transaction', ($this->expense)())->calls('record_transaction', ($this->expense)(['attach_photo' => false, 'photo_message_id' => $this->cash->id]));

    $action = say($this)['actions'][0];

    expect($this->claude->toolResult(1)['code'])->toBe('invalid_input')->and(rows($action['card']))->not->toHaveKey('Photo');
    confirm($this, $action['id'])->assertOk();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('attaches the photo to a payment of something owed and of something that repeats', function () {
    $contact = Tenants::within($this->workspace, fn () => app(SaveContact::class)->handle(null, ['name' => 'Landlord', 'is_vendor' => true]), $this->owner);
    $due = api($this)->postJson('/api/v1/dues', ['contact_id' => $contact->id, 'direction' => 'payable', 'title' => 'Repair', 'amount' => ['amount' => 9000, 'currency' => 'EGP']])->assertCreated()->json('data.id');
    $category = api($this)->getJson('/api/v1/categories?filter[kind]=expense')->json('data.0.id');
    $rent = proposed($this, 'save_scheduled', ['kind' => 'recurring_expense', 'title' => 'Rent', 'amount' => '30', 'account_id' => $this->cash->id, 'category_id' => $category, 'frequency' => 'monthly', 'starts_on' => now()->addDay()->toDateString()]);
    confirm($this, $rent['id'])->assertOk();
    $day = api($this)->getJson('/api/v1/scheduled-occurrences?filter[status]=open&limit=1')->json('data.0.id');

    $this->claude->callsAll([
        ['settle_due', ['due_id' => $due, 'account_id' => $this->cash->id, 'attach_photo' => true]],
        ['settle_scheduled', ['day_id' => $day, 'attach_photo' => true]],
        ['settle_scheduled', ['day_id' => $day, 'skip' => true, 'attach_photo' => true]],
    ]);
    [$repair, $paid, $skipped] = send($this, ['photo' => photo()])->json('data.messages.1.actions');
    expect(rows($repair['card'])['Photo'])->toBe('Attached')->and(rows($paid['card'])['Photo'])->toBe('Attached')->and(rows($skipped['card']))->not->toHaveKey('Photo');
    confirm($this, $repair['id'])->assertOk();
    confirm($this, $paid['id'])->assertOk();

    Tenants::within($this->workspace, function () {
        expect(Attachment::query()->pluck('attachable_id')->sort()->values()->all())->toBe(Transaction::query()->pluck('id')->sort()->values()->all())
            ->and(Attachment::query()->count())->toBe(2);
    });
});

it('saves without the photo when that cannot be attached, and says so first', function (Closure $happens, string $words) {
    $this->claude->calls('record_transaction', ($this->expense)());
    $chat = send($this, ['photo' => photo()])->json('data');
    $id = $chat['messages'][1]['actions'][0]['id'];
    $happens($this);

    confirm($this, $id)->assertApiError(409, 'assistant_action_changed')->assertContract();
    expect(transactionsOf($this))->toBe(0);

    expect(rows(confirm($this, $id)->assertOk()->json('data.card'))['Photo'])->toBe($words)
        ->and(transactionsOf($this))->toBe(1)->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(Tenants::within($this->workspace, fn () => DB::table('usage_counters')->where('metric', 'storage_bytes')->sum('value')))->toEqual(0);
})->with([
    'it is gone' => [fn (object $test) => Tenants::within($test->workspace, fn () => Photo::query()->delete()), 'Not attached, it is not kept any more'],
    'the storage is full' => [fn (object $test) => Features::plan($test->workspace, limits: ['storage_bytes' => 10]), 'Not attached, your storage is full'],
]);

it('says on the card that a member may not add files', function () {
    $member = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['tenancy.view', 'assistant.view', 'accounts.view', 'categories.view', 'transactions.view', 'transactions.create', 'transactions.update']));
    AiConsent::query()->create(['user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $this->claude->calls('record_transaction', ($this->expense)());

    $action = api($this, $member)->post('/api/v1/assistant/conversations', ['photo' => photo()], ['Accept' => 'application/json'])->assertCreated()->json('data.messages.1.actions.0');

    expect(rows($action['card'])['Photo'])->toBe('Not attached, you may not add files here');
});

it('counts the photo in what the same key means', function () {
    $this->claude->says('Nice');
    $file = image();
    $again = fn (array $fields) => send($this, $fields, headers: ['Idempotency-Key' => 'one']);

    $id = $again(['text' => 'Lunch', 'photo' => photo($file)])->assertCreated()->json('data.id');
    expect($again(['text' => 'Lunch', 'photo' => photo($file)])->assertSuccessful()->json('data.id'))->toBe($id);
    $again(['text' => 'Lunch', 'photo' => photo(image(41))])->assertApiError(422, 'idempotency_key_reused');
    $again(['text' => 'Lunch'])->assertApiError(422, 'idempotency_key_reused');

    expect(photosOf($this))->toBe(1)->and($this->claude->requests)->toHaveCount(1);
});

it('draws no photo of a message that is refused or was sent before', function () {
    // This one would be refused if somebody looked at it.
    $photo = fn () => photo(png(9000, 9000));
    $this->claude->says('Nice');
    $chat = send($this, ['text' => 'Hi', 'photo' => photo()], headers: ['Idempotency-Key' => 'one'])->assertCreated()->json('data');
    send($this, ['text' => 'Hi', 'photo' => $photo()], headers: ['Idempotency-Key' => 'one'])->assertApiError(422, 'idempotency_key_reused');

    $answer = fn (string $status) => Tenants::within($this->workspace, fn () => Message::query()->whereKey($chat['messages'][1]['id'])->update(['status' => $status]));
    $answer('thinking');
    send($this, ['photo' => $photo()], $chat['id'])->assertApiError(409, 'assistant_busy');
    $answer('done');
    send($this, ['photo' => $photo()], $chat['id'])->assertValidationFailed(['photo']);

    $credits = fn () => Tenants::within($this->workspace, fn () => DB::table('usage_counters')->where('metric', 'ai_credits'));
    expect($credits()->value('value'))->toBe(1);
    $credits()->update(['value' => 100]);
    send($this, ['photo' => $photo()])->assertApiError(429, 'quota_exceeded');
    AiConsent::query()->delete();
    send($this, ['photo' => $photo()])->assertApiError(403, 'ai_consent_required');
});

it('counts a photo that failed for nothing, neither as a message nor towards the limit of the month', function () {
    AiSettings::query()->create(['id' => 1, 'monthly_limit_micros' => 1_000_000]);
    AiJob::query()->create(['user_id' => $this->owner->id, 'kind' => 'assistant', 'status' => 'done', 'model' => 'claude-opus-5-6', 'cost_micros' => 999_999]);

    send($this, ['photo' => photo('no photo')])->assertValidationFailed(['photo']);
    expect(AiJob::query()->count())->toBe(1);
    $this->claude->fails(529, 'overloaded_error')->fails(529, 'overloaded_error');
    expect(send($this, ['photo' => photo()])->assertCreated()->json('data.messages.1'))->toMatchArray(['status' => 'failed', 'error' => 'unavailable'])
        ->and(app(AiBudget::class)->pausedBecause())->toBeNull()->and(AiMonth::current()->spent()['counted'])->toBe(999_999)
        ->and(api($this)->getJson('/api/v1/me/capabilities')->json('limits.ai_credits.used'))->toBe(0);
});

it('draws one photo at a time', function () {
    $this->claude->says('Nice');
    config(['database.connections.second' => config('database.connections.pgsql')]);
    DB::connection('second')->beginTransaction();
    PhotoFile::takeTurn(DB::connection('second'));
    try {
        send($this, ['photo' => photo()])->assertApiError(503, 'service_unavailable')->assertContract();
    } finally {
        DB::purge('second');
    }
    expect(photosOf($this))->toBe(0)->and($this->claude->requests)->toBe([]);

    send($this, ['photo' => photo()])->assertCreated();
    expect(photosOf($this))->toBe(1);
});

it('forgets the photo with the chat and with the agreement', function (Closure $forget) {
    $this->claude->says('Nice');
    $id = send($this, ['photo' => photo()])->json('data.id');
    expect(DB::table('assistant_photos')->count())->toBe(1);

    $forget($this, $id);

    app(WorkspaceContext::class)->withoutTenancy(fn () => expect(DB::table('assistant_photos')->count())->toBe(0));
})->with([
    'chat' => [fn (object $test, string $id) => api($test)->deleteJson("/api/v1/assistant/conversations/{$id}")->assertNoContent()],
    'agreement' => [fn (object $test) => $test->actingAs($test->owner)->deleteJson('/api/v1/me/ai/consent')->assertOk()],
]);

it('keeps a photo for thirty days, and the chat for longer', function () {
    $this->claude->says('Nice')->says('Still nice');
    $chat = send($this, ['photo' => photo()])->json('data');
    $this->travel(29)->days();
    $this->artisan('assistant:prune-photos')->assertSuccessful();
    expect(photosOf($this))->toBe(1);

    $this->travel(1)->days();
    $this->artisan('assistant:prune-photos')->assertSuccessful();

    expect(photosOf($this))->toBe(0);
    api($this)->getJson("/api/v1/assistant/messages/{$chat['messages'][0]['id']}/photo")->assertNotFound();
    send($this, ['text' => 'Hello?'], $chat['id'])->assertOk()->assertJsonPath('data.messages.0.has_photo', false);
    // The API takes no empty message.
    expect($this->claude->requests[1]['messages'][0]['content'])->toContain('sent a photo');
});

it('keeps the photos of workspaces apart in the database too, and clears them in each', function () {
    $this->claude->says('Nice');
    $other = Tenants::workspace($this->owner);
    foreach ([$this->workspace, $other] as $workspace) {
        $message = Tenants::within($workspace, function () {
            $chat = Conversation::query()->create(['user_id' => $this->owner->id, 'title' => 'x', 'last_message_at' => now()]);

            return $chat->messages()->create(['role' => Message::USER, 'content' => '', 'status' => Message::DONE]);
        });
        Tenants::within($workspace, fn () => $message->photo()->create(['mime' => 'image/jpeg', 'bytes' => "\0\xFF'\\x00", 'source_hash' => str_repeat('a', 64)]));
        expect(Tenants::within($workspace, fn () => Photo::query()->sole()->bytes))->toBe("\0\xFF'\\x00");
    }
    RestrictedDatabaseRole::assume();
    expect(DB::table('assistant_photos')->count())->toBe(0);
    app(WorkspaceContext::class)->runAs($other, function () use ($other) {
        expect(DB::table('assistant_photos')->pluck('workspace_id')->all())->toBe([$other->id])
            ->and(DB::table('assistant_photos')->where('workspace_id', $this->workspace->id)->delete())->toBe(0);
    });

    $this->travel(31)->days();
    $this->artisan('assistant:prune-photos')->expectsOutputToContain('2 photo(s) deleted')->assertSuccessful();
});

it('does not write a photo or its name into the activity log or the queue', function () {
    Queue::fake();
    send($this, ['photo' => photo(name: 'Unmistakable.jpg')])->assertCreated();
    $payload = json_encode(array_map(fn ($job) => serialize($job), Queue::pushedJobs() === [] ? [] : array_column(array_merge(...array_values(Queue::pushedJobs())), 'job')));

    expect($payload)->not->toContain('Unmistakable')->and(strlen((string) $payload))->toBeLessThan(5000)
        ->and(Tenants::within($this->workspace, fn () => ActivityLog::query()->get()->toJson()))->not->toContain('Unmistakable');
});
