<?php

require_once __DIR__.'/Helpers.php';
require_once dirname(__DIR__, 2).'/Admin/Tests/Helpers.php';

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Tests\Fixtures\Models\Record;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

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

it('ends the link when the member it was made for loses the file, and only theirs', function (Closure $lose, bool $ownerToo) {
    $member = Tenants::member($this->workspace, Role::MEMBER);
    $id = upload($this->workspace->owner, $this->workspace, $this->record)->json('data.id');
    $linkOf = fn (User $user): string => Tenants::as($this, $user, $this->workspace)->getJson("/api/v1/attachments/{$id}")->assertOk()->json('data.download_url');
    [$theirs, $owners] = [$linkOf($member), $linkOf($this->workspace->owner)];
    ($this->signedOut)();
    $this->get($theirs)->assertOk();

    $lose($this->workspace, $member, $this->record);

    $this->get($theirs)->assertApiError(404, 'not_found')->assertContract();
    $ownerToo ? $this->get($owners)->assertApiError(404, 'not_found') : $this->get($owners)->assertOk();
})->with([
    'removed' => [fn (Workspace $workspace, User $member) => Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->delete()), false],
    'membership suspended' => [fn (Workspace $workspace, User $member) => Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->update(['status' => WorkspaceMember::SUSPENDED])), false],
    'user suspended' => [fn (Workspace $workspace, User $member) => $member->delete(), false],
    'role without files' => [function (Workspace $workspace, User $member) {
        $role = Tenants::role($workspace, 'No files', ['fx_records.view']);
        Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->update(['role_id' => $role->id]));
    }, false],
    'record turned private' => [fn (Workspace $workspace, User $member, Record $record) => Tenants::within($workspace, fn () => $record->update(['visibility' => 'private'])), false],
    'record deleted' => [fn (Workspace $workspace, User $member, Record $record) => Tenants::within($workspace, fn () => $record->delete()), true],
    'module switched off' => [fn (Workspace $workspace) => Features::disable($workspace, 'fx_records'), true],
]);

it('ends a link that support made together with the impersonation', function () {
    $id = upload($this->workspace->owner, $this->workspace, $this->record)->json('data.id');
    $own = Tenants::as($this, $this->workspace->owner, $this->workspace)->getJson("/api/v1/attachments/{$id}")->json('data.download_url');
    Carbon::setTestNow();
    asSuperAdmin();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $this->workspace->owner_id, 'reason' => 'Ticket 4411: a file does not open'])->assertCreated();
    $link = panel()->withHeader('X-Workspace-Id', $this->workspace->id)->getJson("/api/v1/attachments/{$id}")->assertOk()->json('data.download_url');
    $this->withoutHeader('X-Workspace-Id');
    $this->get($link)->assertOk()->assertContract();

    panel()->deleteJson('/api/v1/impersonation')->assertNoContent();

    $this->get($link)->assertApiError(404, 'not_found')->assertContract();
    Carbon::setTestNow('2027-01-15 10:00:00');
    $this->get($own)->assertOk();
});

it('reads only what is signed', function () {
    $data = upload($this->workspace->owner, $this->workspace, $this->record)->json('data');
    $foreign = workspaceWithRecords();
    ($this->signedOut)();

    foreach ([$foreign->id, ['x'], 7] as $value) {
        $this->json('GET', $data['download_url'], ['workspace' => $value, 'user' => $value, 'device' => $value])->assertOk();
    }

    // Signed by us, but not a link this module makes.
    $good = ['id' => $data['id'], 'workspace' => $this->workspace->id, 'user' => $this->workspace->owner_id];
    foreach ([['workspace' => ['x']], ['user' => ['x']], ['device' => ['x']], ['device' => 'none'], ['user' => 'nobody'], ['workspace' => 'nowhere']] as $odd) {
        $this->get(URL::temporarySignedRoute('attachments.download', now()->addMinute(), [...$good, ...$odd], absolute: false))->assertApiError(404, 'not_found');
    }
    $this->get(URL::temporarySignedRoute('attachments.download', now()->addMinute(), ['id' => $data['id']], absolute: false))->assertApiError(404, 'not_found');
});

it('leaves nothing bound after a download', function (bool $found) {
    $data = upload($this->workspace->owner, $this->workspace, $this->record)->json('data');
    if (! $found) {
        Tenants::within($this->workspace, fn () => $this->record->delete());
    }
    ($this->signedOut)();
    // As in production, where the row-level security counts.
    RestrictedDatabaseRole::assume();

    $this->get($data['download_url'])->assertStatus($found ? 200 : 404);

    $context = app(WorkspaceContext::class);
    expect($context->isBound())->toBeFalse()->and($context->userId())->toBeNull()->and($context->permissions())->toBe([])->and($context->bypassing())->toBeFalse()
        ->and((string) DB::scalar("select current_setting('app.workspace_id', true)"))->toBe('')
        ->and((string) DB::scalar("select current_setting('app.tenancy_bypass', true)"))->toBe('');
})->with([true, false]);
