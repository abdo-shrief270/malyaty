<?php

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Announcements\Models\AnnouncementPerson;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;

require_once __DIR__.'/../../Admin/Tests/Helpers.php';

function announcementOf(array $attributes = []): Announcement
{
    return Announcement::query()->forceCreate(['text_ar' => 'الفواتير جاهزة', 'text_en' => 'Invoices are here', 'published_at' => now(), ...$attributes]);
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-31 10:00', 'UTC'));
    $this->person = User::factory()->create();
    $this->as = fn (?User $user = null) => $this->actingAs($user ?? $this->person, 'sanctum');
    $this->current = fn (?User $user = null): ?string => ($this->as)($user)->getJson('/api/v1/announcements/current')->assertOk()->assertContract()->json('data.id');
    $this->url = '/api/v1/admin/announcements';
});

describe('for a person', function () {
    it('shows the text in both languages and what it opens, and nothing about others', function () {
        ($this->as)()->getJson('/api/v1/announcements/current')->assertOk()->assertContract()->assertExactJson(['data' => null]);

        $announcement = announcementOf(['opens' => '/app/invoices']);
        ($this->as)()->getJson('/api/v1/announcements/current')->assertOk()->assertContract()
            ->assertExactJson(['data' => ['id' => $announcement->id, 'text' => ['ar' => 'الفواتير جاهزة', 'en' => 'Invoices are here'], 'opens' => '/app/invoices', 'ends_at' => null]]);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/announcements/current')->assertUnauthorized();
    });

    it('shows only what is published, has begun and has not ended', function () {
        announcementOf(['published_at' => null]);
        announcementOf(['starts_at' => now()->addSecond()]);
        announcementOf(['ends_at' => now()]);
        expect(($this->current)())->toBeNull();

        $now = announcementOf(['starts_at' => now(), 'ends_at' => now()->addMinute(), 'published_at' => now()->subDay()]);
        expect(($this->current)())->toBe($now->id);
        ($this->as)()->getJson('/api/v1/announcements/current')->assertJsonPath('data.ends_at', $now->ends_at->toIso8601ZuluString());
        $this->travel(1)->minutes();
        // The one that was planned has begun meanwhile.
        expect(($this->current)())->not->toBeNull()->not->toBe($now->id);
    });

    it('shows the one that began last, and the next one after it is closed', function () {
        $planned = announcementOf(['published_at' => now()->subDays(5), 'starts_at' => now()->subHour()]);
        $older = announcementOf(['published_at' => now()->subDays(2)]);
        $newest = announcementOf(['published_at' => now()->subMinute()]);

        foreach ([$newest, $planned, $older] as $announcement) {
            expect(($this->current)())->toBe($announcement->id);
            ($this->as)()->postJson("/api/v1/announcements/{$announcement->id}/close")->assertNoContent()->assertContract();
        }
        expect(($this->current)())->toBeNull()->and(($this->current)(User::factory()->create()))->toBe($newest->id);
    });

    it('is for whoever owns or belongs to a workspace of that kind', function () {
        $byAudience = [];
        foreach (['personal', 'freelance', 'company'] as $audience) {
            $byAudience[$audience] = announcementOf(['audience' => $audience])->id;
        }
        $home = Tenants::workspace();
        $freelance = Tenants::workspace(attributes: ['type' => 'personal', 'persona' => 'freelancer']);
        $company = Tenants::workspace(attributes: ['type' => 'business', 'persona' => 'business']);
        RestrictedDatabaseRole::assume();

        expect(($this->current)())->toBeNull()
            ->and(($this->current)($home->owner))->toBe($byAudience['personal'])
            ->and(($this->current)($freelance->owner))->toBe($byAudience['freelance'])
            ->and(($this->current)($company->owner))->toBe($byAudience['company']);

        // A member, and not any more.
        Tenants::member($company, Role::VIEWER, $this->person);
        expect(($this->current)())->toBe($byAudience['company']);
        Tenants::within($company, fn () => WorkspaceMember::query()->where('user_id', $this->person->id)->update(['status' => WorkspaceMember::SUSPENDED]));
        expect(($this->current)())->toBeNull();
        // Closed.
        $freelance->delete();
        expect(($this->current)($freelance->owner))->toBeNull();
        ($this->as)($freelance->owner)->postJson("/api/v1/announcements/{$byAudience['freelance']}/seen")->assertApiError(404, 'not_found')->assertContract();
    });

    it('counts a person once, for seeing it and for closing it', function () {
        $announcement = announcementOf();
        foreach (['seen', 'seen', 'close', 'close', 'seen'] as $what) {
            ($this->as)()->postJson("/api/v1/announcements/{$announcement->id}/{$what}")->assertNoContent()->assertContract();
            $this->travel(1)->minutes();
        }
        $row = AnnouncementPerson::query()->sole();
        expect($row->user_id)->toBe($this->person->id)->and($row->seen_at->toTimeString())->toBe('10:00:00')->and($row->closed_at->toTimeString())->toBe('10:02:00');

        // Closed without a word that it was seen.
        ($this->as)(User::factory()->create())->postJson("/api/v1/announcements/{$announcement->id}/close")->assertNoContent();
        expect(AnnouncementPerson::query()->whereNotNull('closed_at')->count())->toBe(2);
    });

    it('does not find one that does not show for them', function () {
        $ids = [
            announcementOf(['published_at' => null])->id, announcementOf(['starts_at' => now()->addDay()])->id, announcementOf(['ends_at' => now()->subDay()])->id,
            announcementOf(['audience' => 'company'])->id, '01jabcdefghjkmnpqrstvwxyz0', 'x',
        ];
        foreach ($ids as $id) {
            foreach (['seen', 'close'] as $what) {
                ($this->as)()->postJson("/api/v1/announcements/{$id}/{$what}")->assertApiError(404, 'not_found')->assertContract();
            }
        }
        expect(AnnouncementPerson::query()->count())->toBe(0);
    });

    it('shows it to a super-admin who acts as the user, and counts and closes nothing', function () {
        $announcement = announcementOf();
        asSuperAdmin();
        panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $this->person->id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();
        panel()->getJson('/api/v1/announcements/current')->assertOk()->assertJsonPath('data.id', $announcement->id);
        foreach (['seen', 'close'] as $what) {
            panel()->postJson("/api/v1/announcements/{$announcement->id}/{$what}")->assertApiError(403, 'impersonation_forbidden')->assertContract();
        }
        expect(AnnouncementPerson::query()->count())->toBe(0);
    });
});

describe('in the panel', function () {
    it('is for super-admins only, and asks for the second factor again before a change', function () {
        $announcement = announcementOf();
        foreach ([['GET', ''], ['POST', ''], ['GET', "/{$announcement->id}"], ['PATCH', "/{$announcement->id}"], ['DELETE', "/{$announcement->id}"]] as [$method, $path]) {
            ($this->as)()->json($method, $this->url.$path, ['text_en' => 'Mine'])->assertApiError(403, 'admin_forbidden')->assertContract();
        }

        asSuperAdmin(User::factory()->withTwoFactor()->create());
        expect(panel()->getJson('/api/v1/admin/session')->assertOk()->assertContract()->json('data.sections'))->toContain('announcements');
        $this->travel(16)->minutes();
        panel()->postJson($this->url, [])->assertApiError(403, 'two_factor_required')->assertContract();
        panel()->patchJson("{$this->url}/{$announcement->id}", [])->assertApiError(403, 'two_factor_required')->assertContract();
        panel()->deleteJson("{$this->url}/{$announcement->id}")->assertApiError(403, 'two_factor_required')->assertContract();
        panel()->getJson($this->url)->assertOk();
    });

    it('goes from a draft to showing and ended', function () {
        $admin = asSuperAdmin();
        $id = panel()->postJson($this->url, ['text_en' => 'Work on the app on Friday'])->assertCreated()->assertContract()
            ->assertJsonPath('data.state', 'draft')->assertJsonPath('data.audience', 'all')->assertJsonPath('data.text_ar', null)->json('data.id');
        $url = "{$this->url}/{$id}";
        expect(lastAudit('announcement.created')->only(['admin_id', 'subject_type', 'subject_id', 'subject_label']))
            ->toBe(['admin_id' => $admin->id, 'subject_type' => 'announcement', 'subject_id' => $id, 'subject_label' => 'Work on the app on Friday']);

        // Both languages, or nobody sees it.
        panel()->patchJson($url, ['is_published' => true])->assertValidationFailed(['text_ar'])->assertContract();
        panel()->patchJson($url, ['text_ar' => 'صيانة يوم الجمعة', 'is_published' => true, 'starts_at' => '2027-01-01T09:00:00+02:00', 'ends_at' => '2027-01-08T07:00:00.000Z'])
            ->assertOk()->assertContract()->assertJsonPath('data.state', 'planned')->assertJsonPath('data.starts_at', '2027-01-01T07:00:00Z')->assertJsonPath('data.published_at', '2026-12-31T10:00:00Z');
        expect(lastAudit('announcement.updated')->changes)->toEqual([
            'text_ar' => ['old' => null, 'new' => 'صيانة يوم الجمعة'], 'is_published' => ['old' => false, 'new' => true],
            'starts_at' => ['old' => null, 'new' => '2027-01-01T07:00:00Z'], 'ends_at' => ['old' => null, 'new' => '2027-01-08T07:00:00Z'],
        ]);
        panel()->patchJson($url, ['text_ar' => null])->assertValidationFailed(['text_ar']);

        $this->travelTo(Carbon::parse('2027-01-01 07:00', 'UTC'));
        signInToWeb($admin);
        panel()->getJson($url)->assertOk()->assertContract()->assertJsonPath('data.state', 'showing');
        ($this->as)()->postJson("/api/v1/announcements/{$id}/seen")->assertNoContent();
        ($this->as)(User::factory()->create())->postJson("/api/v1/announcements/{$id}/close")->assertNoContent();
        // It changes for who has it on the screen.
        signInToWeb($admin);
        panel()->patchJson($url, ['text_en' => 'Work on the app tonight'])->assertOk()->assertJsonPath('data.seen', 2)->assertJsonPath('data.closed', 1);
        expect(($this->as)()->getJson('/api/v1/announcements/current')->json('data.text.en'))->toBe('Work on the app tonight');

        signInToWeb($admin);
        $this->travel(1)->minutes();
        panel()->patchJson($url, ['ends_at' => now()->toIso8601ZuluString()])->assertOk()->assertJsonPath('data.state', 'ended');
        expect(($this->current)())->toBeNull();
    });

    it('makes a published one a draft again, and logs nothing when nothing changes', function () {
        $announcement = announcementOf();
        asSuperAdmin();
        foreach ([[], ['is_published' => true], ['text_en' => 'Invoices are here', 'audience' => 'all']] as $same) {
            panel()->patchJson("{$this->url}/{$announcement->id}", $same)->assertOk()->assertJsonPath('data.state', 'showing');
        }
        expect(AdminAuditLog::query()->where('action', 'announcement.updated')->count())->toBe(0);
        panel()->patchJson("{$this->url}/{$announcement->id}", ['is_published' => false])->assertOk()->assertJsonPath('data.state', 'draft')->assertJsonPath('data.published_at', null);
        panel()->getJson('/api/v1/admin/audit-log?filter[subject_type]=announcement')->assertOk()->assertContract()->assertJsonPath('data.0.summary', __('admin::audit.actions.announcement.updated'));
    });

    it('refuses what is no line of text, no page of the app or no moment', function (string $field, mixed $value) {
        asSuperAdmin();
        panel()->postJson($this->url, ['text_ar' => 'نص', 'text_en' => 'Text', 'is_published' => true, $field => $value])->assertValidationFailed([$field])->assertContract();
        expect(Announcement::query()->count())->toBe(0);
    })->with([
        ['text_en', null], ['text_en', '  '], ['text_en', str_repeat('a', 201)], ['text_en', "Two\nlines"], ['text_en', "Two\u{2028}lines"], ['text_en', "a\0b"], ['text_en', ['a']],
        ['audience', 'business'], ['audience', null], ['audience', ['all']],
        ['opens', '/app'], ['opens', '/app/'], ['opens', '/app//evil.test'], ['opens', '//evil.test/app/x'], ['opens', 'https://evil.test/app/x'], ['opens', '/app/../admin'], ['opens', '/app/x?y=1'],
        ['opens', '/app/x#y'], ['opens', '/app/%2e%2e'], ['opens', '/admin/users'], ['opens', '/apple/x'], ['opens', '/app/a\\b'], ['opens', '/app/'.str_repeat('a', 100)], ['opens', ['/app/x']],
        ['starts_at', 'tomorrow'], ['starts_at', '2027-01-01'], ['starts_at', '2027-01-01T09:00:00'], ['starts_at', '2027-02-30T09:00:00Z'], ['starts_at', '0000-01-01T00:00:00Z'], ['starts_at', '9999-12-31T23:59:59-12:00'], ['ends_at', 5],
        ['is_published', 'maybe'], ['is_published', null],
    ]);

    it('ends after it starts, whichever of the two is sent', function () {
        asSuperAdmin();
        panel()->postJson($this->url, ['starts_at' => '2027-01-02T09:00:00Z', 'ends_at' => '2027-01-02T09:00:00Z'])->assertValidationFailed(['ends_at'])->assertContract();
        $id = panel()->postJson($this->url, ['text_en' => 'x', 'opens' => '/app/invoices/New-1', 'starts_at' => '2027-01-02T09:00Z', 'ends_at' => '2027-01-03T09:00:00Z'])->assertCreated()->json('data.id');
        panel()->patchJson("{$this->url}/{$id}", ['starts_at' => '2027-01-04T09:00:00Z'])->assertValidationFailed(['ends_at']);
        panel()->patchJson("{$this->url}/{$id}", ['starts_at' => null, 'ends_at' => null, 'opens' => null])->assertOk()->assertContract()->assertJsonPath('data.starts_at', null)->assertJsonPath('data.opens', null);
    });

    it('ends one that shows or is planned by the clock of the server', function () {
        $shows = announcementOf(['starts_at' => now(), 'ends_at' => now()->addDay()]);
        $planned = announcementOf(['starts_at' => now()->addDay()]);
        asSuperAdmin();
        $end = fn (Announcement $announcement, array $more = []) => panel()->patchJson("{$this->url}/{$announcement->id}", ['ends_now' => true, ...$more]);

        foreach ([$shows, $planned] as $announcement) {
            $end($announcement)->assertOk()->assertContract()->assertJsonPath('data.state', 'ended')->assertJsonPath('data.ends_at', '2026-12-31T10:00:00Z');
        }
        expect(lastAudit('announcement.updated')->changes)->toEqual(['ends_at' => ['old' => null, 'new' => '2026-12-31T10:00:00Z']]);
        // Again changes nothing, and its words can still be corrected.
        $this->travel(1)->hours();
        $end($planned)->assertOk()->assertJsonPath('data.ends_at', '2026-12-31T10:00:00Z');
        expect(AdminAuditLog::query()->where('action', 'announcement.updated')->count())->toBe(2);
        panel()->patchJson("{$this->url}/{$planned->id}", ['text_en' => 'Corrected', 'starts_at' => $planned->starts_at->toIso8601ZuluString()])->assertOk();
        panel()->patchJson("{$this->url}/{$planned->id}", ['starts_at' => now()->addDays(2)->toIso8601ZuluString()])->assertValidationFailed(['ends_at']);
        $this->travel(2)->days();
        expect(($this->current)())->toBeNull();
    });

    it('ends no draft, and not at two moments', function () {
        $draft = announcementOf(['published_at' => null]);
        $shows = announcementOf();
        asSuperAdmin();
        $refused = [[$draft, []], [$draft, ['is_published' => true]], [$shows, ['is_published' => false]], [$shows, ['ends_at' => '2027-01-02T09:00:00Z']], [$shows, ['ends_at' => null]], [$shows, ['ends_now' => false]], [$shows, ['ends_now' => 'x']]];
        foreach ($refused as [$announcement, $with]) {
            panel()->patchJson("{$this->url}/{$announcement->id}", ['ends_now' => true, ...$with])->assertValidationFailed(['ends_now'])->assertContract();
        }
        panel()->postJson($this->url, ['text_en' => 'x', 'ends_now' => true])->assertValidationFailed(['ends_now']);
        expect($shows->refresh()->state())->toBe('showing')->and($draft->refresh()->ends_at)->toBeNull();
    });

    it('deletes one with who saw it', function () {
        $announcement = announcementOf();
        AnnouncementPerson::query()->create(['announcement_id' => $announcement->id, 'user_id' => $this->person->id, 'seen_at' => now()]);
        asSuperAdmin();
        panel()->deleteJson("{$this->url}/{$announcement->id}")->assertNoContent()->assertContract();
        expect(AnnouncementPerson::query()->count())->toBe(0)->and(lastAudit('announcement.deleted')->subject_label)->toBe('Invoices are here');

        foreach (['getJson', 'patchJson', 'deleteJson'] as $method) {
            panel()->{$method}("{$this->url}/{$announcement->id}")->assertApiError(404, 'not_found')->assertContract();
        }
    });

    it('pages through them, the newest first', function () {
        $ids = array_map(fn (int $n): string => announcementOf(['created_at' => now()->subDays(intdiv($n, 2))])->id, range(0, 4));
        asSuperAdmin();
        [$seen, $cursor] = [[], null];
        do {
            $page = panel()->getJson("{$this->url}?limit=2".($cursor === null ? '' : "&cursor={$cursor}"))->assertOk()->assertContract();
            $seen = [...$seen, ...$page->json('data.*.id')];
        } while (($cursor = $page->json('meta.next_cursor')) !== null);
        expect($seen)->toHaveCount(5)->toEqualCanonicalizing($ids)->and($seen[4])->toBe($ids[4]);

        $forged = (new Cursor(['created_at' => 'yesterday-ish', 'announcements.id' => 'x']))->encode();
        // The forged one last: it ends the transaction of the test.
        foreach (['cursor=x' => 'cursor', 'limit=0' => 'limit', "cursor={$forged}" => 'cursor'] as $query => $field) {
            panel()->getJson("{$this->url}?{$query}")->assertValidationFailed([$field])->assertContract();
        }
    });
});
