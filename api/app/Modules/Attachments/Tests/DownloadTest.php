<?php

require_once __DIR__.'/Helpers.php';

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    setUpAttachments();
    Carbon::setTestNow('2027-01-15 10:00:00');
    $this->workspace = workspaceWithRecords();
    $this->record = recordOf($this->workspace);
    $this->signedOut = function (): void {
        Auth::forgetGuards();
        $this->flushHeaders();
    };
});

it('sends the file to whoever has the link, as a download that no browser runs', function (string $name, string $content, string $mime, string $savedAs) {
    $url = upload($this->workspace->owner, $this->workspace, $this->record, ['file' => UploadedFile::fake()->createWithContent($name, $content)])
        ->assertCreated()->json('data.download_url');
    ($this->signedOut)();

    $response = $this->get($url)->assertOk()->assertContract()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Length', (string) strlen($content))
        ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    expect($response->streamedContent())->toBe($content)
        ->and(explode(';', (string) $response->headers->get('Content-Type'))[0])->toBe($mime)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')->toEndWith($savedAs)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    ['فاتورة.pdf', "%PDF-1.4\n", 'application/pdf', "filename=attachment.pdf; filename*=utf-8''".rawurlencode('فاتورة.pdf')],
    ['page.html', "hello\n", 'text/plain', "filename=attachment.txt; filename*=utf-8''page.html.txt"],
    ['50% off ⁄ now.csv', "a,b\n", 'text/csv', "filename=attachment.csv; filename*=utf-8''".rawurlencode('50% off ⁄ now.csv')],
]);

it('makes links that end, and that nobody can change', function () {
    $data = upload($this->workspace->owner, $this->workspace, $this->record)->json('data');
    $other = upload($this->workspace->owner, $this->workspace, $this->record)->json('data.id');
    $foreign = workspaceWithRecords();
    expect($data['download_url_expires_at'])->toBe('2027-01-15T10:05:00Z');
    ($this->signedOut)();

    $this->get(str_replace($data['id'], $other, $data['download_url']))->assertApiError(403, 'forbidden')->assertContract();
    $this->get(str_replace($this->workspace->id, $foreign->id, $data['download_url']))->assertApiError(403, 'forbidden');
    $this->get('/api/v1/attachments/'.$data['id'].'/download')->assertApiError(403, 'forbidden');
    // The host is not signed: the link holds behind a proxy.
    $this->get(preg_replace('~^https?://[^/]+~', 'https://api.example.test', $data['download_url']))->assertOk();

    Carbon::setTestNow('2027-01-15 10:05:01');
    $this->get($data['download_url'])->assertApiError(403, 'forbidden')->assertContract();

    $fresh = Tenants::as($this, $this->workspace->owner, $this->workspace)->getJson('/api/v1/attachments/'.$data['id'])->json('data.download_url');
    ($this->signedOut)();
    $this->get($fresh)->assertOk();
});

it('ends the link with the file, its file on the disk or its workspace', function () {
    $links = [];
    foreach (['deleted', 'lost', 'closed'] as $case) {
        $links[$case] = upload($this->workspace->owner, $this->workspace, $this->record)->json('data');
    }

    Tenants::as($this, $this->workspace->owner, $this->workspace)->deleteJson('/api/v1/attachments/'.$links['deleted']['id'])->assertNoContent();
    $this->get($links['deleted']['download_url'])->assertApiError(404, 'not_found')->assertContract();

    $path = Tenants::within($this->workspace, fn () => Attachment::query()->findOrFail($links['lost']['id'])->path);
    Storage::disk('local')->delete($path);
    $this->get($links['lost']['download_url'])->assertApiError(404, 'not_found')->assertContract();

    $this->workspace->delete();
    $this->get($links['closed']['download_url'])->assertApiError(404, 'not_found')->assertContract();
});
