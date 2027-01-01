<?php

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Admin\Models\UserNote;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/Helpers.php';

it('keeps a note about a user for support', function () {
    $this->travelTo('2026-12-31 10:00:00');
    $user = User::factory()->create();
    $admin = asSuperAdmin();
    RestrictedDatabaseRole::assume();
    $url = "/api/v1/admin/users/{$user->id}/note";
    expect(panel()->getJson('/api/v1/admin/users/'.$user->id)->assertOk()->assertContract()->json('data.support_note'))->toBeNull();

    $note = ['note' => 'Asked for a logo on the PDF.', 'updated_by' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email], 'updated_at' => '2026-12-31T10:00:00Z'];
    expect(panel()->putJson($url, ['note' => ' Asked for a logo on the PDF. '])->assertOk()->assertContract()->json('data.support_note'))->toBe($note)
        ->and(panel()->getJson('/api/v1/admin/users/'.$user->id)->json('data.support_note'))->toBe($note);
    // The same again changes nothing, and is no entry.
    $this->travel(1)->hours();
    expect(panel()->putJson($url, ['note' => 'Asked for a logo on the PDF.'])->assertOk()->json('data.support_note'))->toBe($note);
    panel()->putJson($url, ['note' => '0'])->assertOk()->assertJsonPath('data.support_note.note', '0')->assertJsonPath('data.support_note.updated_at', '2026-12-31T11:00:00Z');

    panel()->putJson($url, ['note' => null])->assertOk()->assertContract()->assertJsonPath('data.support_note', null);
    panel()->putJson($url, ['note' => '  '])->assertOk()->assertJsonPath('data.support_note', null);
    expect(UserNote::query()->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'user.note_changed')->orderBy('id')->get()->map(fn (AdminAuditLog $entry) => [$entry->subject_id, $entry->changes])->all())
        ->toBe([[$user->id, ['removed' => false]], [$user->id, ['removed' => false]], [$user->id, ['removed' => true]]]);
});

it('refuses forged notes and people who are not there', function () {
    $user = User::factory()->create();
    asSuperAdmin();
    foreach ([[], ['note' => ['x']], ['note' => 5], ['note' => str_repeat('x', 2001)], ['note' => "a\0b"], ['note' => "a\tb"], ['note' => "a\x1bb"]] as $body) {
        panel()->putJson("/api/v1/admin/users/{$user->id}/note", $body)->assertValidationFailed(['note'])->assertContract();
    }
    panel()->putJson("/api/v1/admin/users/{$user->id}/note", ['note' => str_repeat('ن', 2000)])->assertOk();
    panel()->putJson("/api/v1/admin/users/{$user->id}/note", ['note' => "One\r\n\nTwo"])->assertOk()->assertJsonPath('data.support_note.note', "One\r\n\nTwo");
    panel()->putJson('/api/v1/admin/users/01jabcdefghjkmnpqrstvwxyz0/note', ['note' => 'x'])->assertApiError(404, 'not_found')->assertContract();
});

it('shows the note nowhere but on the user in the panel', function () {
    $workspace = Tenants::workspace();
    $user = $workspace->owner;
    asSuperAdmin();
    panel()->putJson("/api/v1/admin/users/{$user->id}/note", ['note' => 'secret-note'])->assertOk();
    foreach (['users', 'workspaces/'.$workspace->id, 'audit-log'] as $path) {
        expect(panel()->getJson('/api/v1/admin/'.$path)->assertOk()->getContent())->toContain($user->email)->not->toContain('secret-note')->not->toContain('support_note');
    }

    // Also not to an admin who acts as them.
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $user->id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();
    foreach (['me', 'members', 'me/capabilities', 'activity'] as $path) {
        $answer = panel()->withHeader('X-Workspace-Id', $workspace->id)->getJson('/api/v1/'.$path)->getContent();
        expect($answer)->not->toContain('secret-note')->not->toContain('support_note');
    }
});

it('takes no control characters in anything that is typed in the panel', function () {
    $workspace = Tenants::workspace();
    asSuperAdmin();
    $plan = ['key' => 'x', 'name' => 'X'];
    foreach ([
        ['POST', "users/{$workspace->owner_id}/suspend", ['reason' => "Chargeback\0fraud"], 'reason'],
        ['POST', "workspaces/{$workspace->id}/close", ['reason' => "Chargeback\0fraud"], 'reason'],
        ['POST', 'impersonations', ['user_id' => $workspace->owner_id, 'reason' => "Ticket 4411:\0 nothing loads"], 'reason'],
        ['POST', 'impersonations', ['user_id' => "a\0b", 'reason' => 'Ticket 4411: nothing loads'], 'user_id'],
        ['PUT', "workspaces/{$workspace->id}/plan", ['plan_id' => "a\0b"], 'plan_id'],
        ['POST', 'plans', [...$plan, 'name' => "a\0b"], 'name'],
        ['POST', 'plans', [...$plan, 'key' => "a\0b"], 'key'],
        ['POST', 'plans', [...$plan, 'key' => "abc\n"], null],
    ] as [$method, $path, $body, $field]) {
        $answer = panel()->json($method, '/api/v1/admin/'.$path, $body);
        // The last line break is taken off before anybody looks.
        $field === null ? $answer->assertCreated() : $answer->assertValidationFailed([$field])->assertContract();
    }
    // Over several lines is fine where a sentence is asked for.
    panel()->postJson("/api/v1/admin/workspaces/{$workspace->id}/close", ['reason' => "Chargeback\nfraud"])->assertOk();
    foreach (['users/a%00b', 'workspaces/a%00b', 'plans/a%00b'] as $path) {
        panel()->getJson('/api/v1/admin/'.$path)->assertStatus(404);
    }
});
