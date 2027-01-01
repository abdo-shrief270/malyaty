<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Notifications\FeedbackAnswered;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/Helpers.php';

it('is a part of the panel, for super-admins only', function () {
    $item = messageOf();
    $routes = [['GET', ''], ['GET', '/summary'], ['GET', '/'.$item->id], ['PATCH', '/'.$item->id], ['POST', "/{$item->id}/answer"]];
    foreach ($routes as [$method, $path]) {
        appOf($item->user)->json($method, '/api/v1/admin/feedback'.$path, ['status' => 'done', 'answer' => 'x'])->assertApiError(403, 'admin_forbidden')->assertContract();
    }
    expect($item->refresh()->status)->toBe('new')->and($item->answer)->toBeNull();

    asSuperAdmin();
    expect(panel()->getJson('/api/v1/admin/session')->assertOk()->assertContract()->json('data.sections'))->toContain('feedback');
});

it('asks for the second factor again before a change', function () {
    $item = messageOf();
    asSuperAdmin(User::factory()->withTwoFactor()->create());
    $this->travel(16)->minutes();

    panel()->patchJson('/api/v1/admin/feedback/'.$item->id, ['status' => 'done'])->assertApiError(403, 'two_factor_required')->assertContract();
    panel()->postJson("/api/v1/admin/feedback/{$item->id}/answer", ['answer' => 'x'])->assertApiError(403, 'two_factor_required')->assertContract();
    panel()->getJson('/api/v1/admin/feedback/'.$item->id)->assertOk();
});

it('lists, filters, searches and sorts the messages', function () {
    $mona = User::factory()->create(['name' => 'Mona Adel', 'email' => 'mona@clinic.example']);
    $mona->delete();
    $old = messageOf($mona, ['title' => 'Dates are cut off', 'status' => 'done', 'created_at' => now()->subDays(3)]);
    $idea = ideaOf(votes: 2, title: 'Save 100% of it');
    $idea->forceFill(['created_at' => now()->subDay()])->save();
    $new = messageOf(null, ['title' => 'Thank you', 'kind' => 'other', 'body' => 'It took one minute']);
    asSuperAdmin();
    $ids = fn (string $query = ''): array => panel()->getJson('/api/v1/admin/feedback?'.$query)->assertOk()->assertContract()->json('data.*.id');

    expect($ids())->toBe([$new->id, $idea->id, $old->id])
        ->and($ids('sort=created_at'))->toBe([$old->id, $idea->id, $new->id])
        ->and($ids('sort=-votes'))->toBe([$idea->id, $new->id, $old->id])
        ->and($ids('filter[status]=done'))->toBe([$old->id])
        ->and($ids('filter[status]=new&filter[kind]=idea'))->toBe([$idea->id])
        ->and($ids('search=ONE+minute'))->toBe([$new->id])
        ->and($ids('search=cut+off'))->toBe([$old->id])
        ->and($ids('search=mona@'))->toBe([$old->id])
        ->and($ids('search=mona+adel&filter[status]=new'))->toBe([])
        // As it is typed.
        ->and($ids('search='.urlencode('0%')))->toBe([$idea->id])
        ->and($ids('search='.urlencode('_')))->toBe([]);

    $rows = panel()->getJson('/api/v1/admin/feedback')->json('data');
    expect($rows[2]['user'])->toBe(['id' => $mona->id, 'name' => 'Mona Adel', 'email' => 'mona@clinic.example'])->and($rows[1]['votes'])->toBe(2);
});

it('pages by votes, and refuses a query it does not understand', function () {
    foreach ([1, 3, 1, 1] as $votes) {
        ideaOf(votes: $votes);
    }
    asSuperAdmin();
    $first = panel()->getJson('/api/v1/admin/feedback?sort=-votes&limit=2')->assertOk();
    $second = panel()->getJson('/api/v1/admin/feedback?sort=-votes&limit=2&search=budget&cursor='.$first->json('meta.next_cursor'))->assertOk();
    expect([...$first->json('data.*.votes'), ...$second->json('data.*.votes')])->toBe([3, 1, 1, 1])
        ->and(array_unique([...$first->json('data.*.id'), ...$second->json('data.*.id')]))->toHaveCount(4);

    foreach (['filter[status]=closed' => 'filter.status', 'filter[kind][]=bug' => 'filter.kind', 'filter=new' => 'filter', 'sort=votes' => 'sort', 'sort=title' => 'sort', 'search='.str_repeat('a', 101) => 'search', 'cursor=x' => 'cursor'] as $query => $field) {
        panel()->getJson('/api/v1/admin/feedback?'.$query)->assertValidationFailed([$field])->assertContract();
    }
    $forged = (new Cursor(['created_at' => 'yesterday-ish', 'feedback_items.id' => 'x']))->encode();
    panel()->getJson('/api/v1/admin/feedback?cursor='.$forged)->assertValidationFailed(['cursor']);
});

it('counts what waits', function () {
    asSuperAdmin();
    panel()->getJson('/api/v1/admin/feedback/summary')->assertOk()->assertContract()
        ->assertExactJson(['data' => ['counts' => ['new' => 0, 'planned' => 0, 'done' => 0, 'declined' => 0], 'waiting' => 0, 'newest_new' => null]]);

    messageOf(null, ['created_at' => now()->subHour()]);
    $newest = messageOf(null, ['title' => 'The newest']);
    messageOf(null, ['status' => 'done', 'created_at' => now()->addHour()]);
    panel()->getJson('/api/v1/admin/feedback/summary')->assertOk()->assertContract()->assertExactJson(['data' => [
        'counts' => ['new' => 2, 'planned' => 0, 'done' => 1, 'declined' => 0], 'waiting' => 2, 'newest_new' => ['id' => $newest->id, 'title' => 'The newest', 'kind' => 'bug'],
    ]]);
});

it('does not wait for what was answered, and leaves its status', function () {
    $waits = messageOf(null, ['title' => 'Waits', 'created_at' => now()->subHour()]);
    $answered = messageOf();
    $nobodys = ideaOf();
    $nobodys->forceFill(['user_id' => null])->save();
    asSuperAdmin();
    panel()->postJson("/api/v1/admin/feedback/{$answered->id}/answer", ['answer' => 'Thank you'])->assertOk();

    expect(panel()->getJson('/api/v1/admin/feedback/summary')->assertOk()->assertContract()->json('data'))->toBe([
        'counts' => ['new' => 3, 'planned' => 0, 'done' => 0, 'declined' => 0], 'waiting' => 1, 'newest_new' => ['id' => $waits->id, 'title' => 'Waits', 'kind' => 'bug'],
    ]);
});

it('lists and counts the messages of one person', function () {
    [$mona, $karim, $silent] = User::factory()->count(3)->create();
    $bug = messageOf($mona, ['created_at' => now()->subHour()]);
    $idea = messageOf($mona, ['kind' => 'idea', 'title' => 'Mine', 'status' => 'planned']);
    messageOf($karim, ['title' => 'The newest', 'created_at' => now()->addHour()]);
    asSuperAdmin();
    $ids = fn (string $user, string $more = ''): array => panel()->getJson("/api/v1/admin/feedback?filter[user_id]={$user}{$more}")->assertOk()->assertContract()->json('data.*.id');
    $summary = fn (string $user): array => panel()->getJson("/api/v1/admin/feedback/summary?filter[user_id]={$user}")->assertOk()->assertContract()->json('data');

    expect($ids($mona->id))->toBe([$idea->id, $bug->id])
        ->and($ids($mona->id, '&filter[status]=new'))->toBe([$bug->id])
        ->and($summary($mona->id))->toBe(['counts' => ['new' => 1, 'planned' => 1, 'done' => 0, 'declined' => 0], 'waiting' => 1, 'newest_new' => ['id' => $bug->id, 'title' => 'It does not open', 'kind' => 'bug']]);
    foreach ([$silent->id, '01jabcdefghjkmnpqrstvwxyz0', 'x'] as $nobody) {
        expect($ids($nobody))->toBe([])->and($summary($nobody))->toBe(['counts' => ['new' => 0, 'planned' => 0, 'done' => 0, 'declined' => 0], 'waiting' => 0, 'newest_new' => null]);
    }
    foreach (['', '/summary'] as $path) {
        foreach (['filter[user_id][]=x', 'filter[user_id]='.str_repeat('a', 27), 'filter[user_id]=a%00b'] as $query) {
            panel()->getJson("/api/v1/admin/feedback{$path}?{$query}")->assertValidationFailed(['filter.user_id'])->assertContract();
        }
        panel()->getJson("/api/v1/admin/feedback{$path}?filter=x")->assertValidationFailed(['filter'])->assertContract();
    }
});

it('shows one message with who sent it and from where, and nothing of their money', function () {
    $workspace = Tenants::workspace(attributes: ['name' => 'Home']);
    $account = Accounts::make($workspace, ['name' => 'Secret savings'], 7654321);
    Transactions::expense($workspace, $account, 98765, ['description' => 'Secret dinner']);
    $item = messageOf($workspace->owner, ['workspace_id' => $workspace->id, 'page' => '/app/budgets', 'platform' => 'ios', 'locale' => 'ar', 'body' => 'Every time.', 'admin_note' => 'Asked before.']);
    asSuperAdmin();
    RestrictedDatabaseRole::assume();

    $response = panel()->getJson('/api/v1/admin/feedback/'.$item->id)->assertOk()->assertContract();
    expect($response->json('data'))->toMatchArray([
        'id' => $item->id, 'body' => 'Every time.', 'page' => '/app/budgets', 'platform' => 'ios', 'locale' => 'ar', 'admin_note' => 'Asked before.', 'answer' => null, 'votes' => 0,
        'user' => ['id' => $workspace->owner_id, 'name' => $workspace->owner->name, 'email' => $workspace->owner->email], 'workspace' => ['id' => $workspace->id, 'name' => 'Home'],
    ]);
    $everything = $response->getContent().panel()->getJson('/api/v1/admin/feedback')->getContent().panel()->getJson('/api/v1/admin/feedback/summary')->getContent();
    foreach (['Secret', '7654321', '98765', $account->id] as $secret) {
        expect($everything)->not->toContain($secret);
    }

    foreach (['getJson' => '', 'patchJson' => '', 'postJson' => '/answer'] as $method => $path) {
        $data = ['answer' => 'x'];
        ($method === 'getJson' ? panel()->getJson('/api/v1/admin/feedback/01jabcdefghjkmnpqrstvwxyz0') : panel()->{$method}('/api/v1/admin/feedback/01jabcdefghjkmnpqrstvwxyz0'.$path, $data))
            ->assertApiError(404, 'not_found')->assertContract();
    }
});

it('changes the status, who sees it and the note, and logs what changed without the note', function () {
    $item = messageOf(null, ['kind' => 'idea', 'title' => 'One budget for two']);
    $admin = asSuperAdmin();
    $url = '/api/v1/admin/feedback/'.$item->id;

    panel()->patchJson($url, ['status' => 'planned', 'is_public' => true, 'admin_note' => 'Fits what we have'])->assertOk()->assertContract()
        ->assertJsonPath('data.status', 'planned')->assertJsonPath('data.is_public', true)->assertJsonPath('data.admin_note', 'Fits what we have');
    $entry = lastAudit('feedback.updated');
    expect($entry->admin_id)->toBe($admin->id)->and($entry->subject_type)->toBe('feedback')->and($entry->subject_id)->toBe($item->id)->and($entry->subject_label)->toBe('One budget for two')
        ->and($entry->changes)->toEqual(['status' => ['old' => 'new', 'new' => 'planned'], 'is_public' => ['old' => false, 'new' => true], 'admin_note' => 'changed']);

    // The same again, or nothing at all, is no change.
    panel()->patchJson($url, ['status' => 'planned', 'is_public' => true])->assertOk();
    panel()->patchJson($url)->assertOk();
    expect(AdminAuditLog::query()->where('action', 'feedback.updated')->count())->toBe(1);

    panel()->patchJson($url, ['admin_note' => "One\nTwo"])->assertOk()->assertJsonPath('data.admin_note', "One\nTwo");
    panel()->patchJson($url, ['admin_note' => ''])->assertOk()->assertJsonPath('data.admin_note', null)->assertJsonPath('data.status', 'planned');
    panel()->getJson('/api/v1/admin/audit-log?filter[subject_type]=feedback')->assertOk()->assertContract()->assertJsonPath('data.0.summary', __('admin::audit.actions.feedback.updated'));

    foreach ([['status' => 'closed'], ['status' => null], ['is_public' => 'maybe'], ['is_public' => null], ['admin_note' => str_repeat('a', 2001)], ['admin_note' => "a\0b"], ['admin_note' => "a\tb"]] as $data) {
        panel()->patchJson($url, $data)->assertValidationFailed([array_key_first($data)])->assertContract();
    }
});

it('shows nothing but ideas to everybody', function () {
    $item = messageOf();
    asSuperAdmin();

    panel()->patchJson('/api/v1/admin/feedback/'.$item->id, ['status' => 'done', 'is_public' => true])->assertValidationFailed(['is_public'])->assertContract();
    expect($item->refresh()->status)->toBe('new')->and(AdminAuditLog::query()->where('action', 'feedback.updated')->count())->toBe(0);
    panel()->patchJson('/api/v1/admin/feedback/'.$item->id, ['is_public' => false])->assertOk();
});

it('hides an idea again and keeps its votes', function () {
    $idea = ideaOf(votes: 2);
    asSuperAdmin();
    panel()->patchJson('/api/v1/admin/feedback/'.$idea->id, ['is_public' => false])->assertOk()->assertJsonPath('data.votes', 2);
    adminNewVisitor();
    expect(appOf(User::factory()->create())->getJson('/api/v1/feedback?scope=ideas')->json('data'))->toBe([]);
});

it('answers in the app and by email, in the language of the person', function () {
    $person = User::factory()->create(['locale' => 'ar', 'email' => 'karim@example.test']);
    $item = messageOf($person, ['title' => '<b>Budget</b>']);
    asSuperAdmin();

    $answer = "Good idea.\n<a href=\"https://evil.test\">Look</a>";
    panel()->postJson("/api/v1/admin/feedback/{$item->id}/answer", ['answer' => $answer])->assertOk()->assertContract()
        ->assertJsonPath('meta.emailed', true)->assertJsonPath('data.answer', $answer)->assertJsonPath('data.status', 'new');

    $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($mail->getTo()[0]->getAddress())->toBe('karim@example.test')
        ->and($mail->getSubject())->toBe(__('feedback::mail.answered.subject', locale: 'ar'));
    $html = (string) $mail->getHtmlBody();
    preg_match_all('/href="([^"]+)"/', $html, $links);
    expect($html)->toContain('dir="rtl"')->toContain('&lt;b&gt;Budget&lt;/b&gt;')->toContain('Good idea.<br')->not->toContain('<b>')
        ->and(array_unique($links[1]))->toBe([config('product.web_url').'/app/settings/feedback']);

    $entry = lastAudit('feedback.answered');
    expect($entry->subject_id)->toBe($item->id)->and($entry->changes)->toBe(['emailed' => true]);
    adminNewVisitor();
    appOf($person)->getJson('/api/v1/feedback')->assertJsonPath('data.0.answer', $answer);
});

it('sends another answer in place of the last one', function () {
    Notification::fake();
    $item = messageOf();
    asSuperAdmin();
    foreach (['First', 'Second'] as $answer) {
        panel()->postJson("/api/v1/admin/feedback/{$item->id}/answer", ['answer' => $answer])->assertOk()->assertJsonPath('meta.emailed', true);
    }

    expect($item->refresh()->answer)->toBe('Second');
    [$first, $second] = Notification::sent($item->user, FeedbackAnswered::class)->all();
    // The first one, if it is still waiting for the mail server.
    expect($first->shouldSend($item->user))->toBeFalse()->and($second->shouldSend($item->user))->toBeTrue();
    // They changed their address since, or were suspended.
    $item->user->forceFill(['email_verified_at' => null])->save();
    expect($second->shouldSend($item->user))->toBeFalse();
    $item->user->forceFill(['email_verified_at' => now()])->save();
    $item->user->delete();
    expect($second->shouldSend($item->user))->toBeFalse();
});

it('keeps an answer to somebody who is suspended, gone or without a confirmed address, and writes to nobody', function () {
    Notification::fake();
    $suspended = messageOf();
    $suspended->user->delete();
    // Anybody can sign up with an address that is not theirs.
    $unconfirmed = messageOf(User::factory()->unverified()->create());
    $gone = FeedbackItem::query()->forceCreate(['kind' => 'idea', 'title' => 'Nobody\'s idea', 'is_public' => true, 'platform' => 'web', 'locale' => 'ar']);
    asSuperAdmin();

    foreach ([$suspended, $unconfirmed, $gone] as $item) {
        panel()->postJson("/api/v1/admin/feedback/{$item->id}/answer", ['answer' => 'Thank you'])->assertOk()->assertContract()
            ->assertJsonPath('meta.emailed', false)->assertJsonPath('data.answer', 'Thank you');
    }
    Notification::assertNothingSent();
    expect(lastAudit('feedback.answered')->changes)->toBe(['emailed' => false]);
    panel()->getJson('/api/v1/admin/feedback')->assertOk()->assertContract();

    foreach (['', '   ', null, ['x'], str_repeat('a', 2001), "a\0b"] as $answer) {
        panel()->postJson("/api/v1/admin/feedback/{$gone->id}/answer", ['answer' => $answer])->assertValidationFailed(['answer'])->assertContract();
    }
});

it('mails the same answer later when it could not be mailed at first, and never twice', function () {
    Notification::fake();
    $item = messageOf(User::factory()->unverified()->create());
    asSuperAdmin();
    $emailed = fn () => panel()->getJson('/api/v1/admin/feedback/'.$item->id)->assertOk()->assertContract()->json('data.answer_emailed');
    $send = fn (string $answer) => panel()->postJson("/api/v1/admin/feedback/{$item->id}/answer", ['answer' => $answer])->assertOk()->assertContract()->json();
    expect($emailed())->toBeNull();

    $first = $send('Thank you');
    expect([$first['meta']['emailed'], $first['data']['answer_emailed'], $emailed()])->toBe([false, false, false]);
    $this->travel(1)->hours();
    // It still cannot be: nothing happens.
    expect($send('Thank you')['meta']['emailed'])->toBeFalse()->and(AdminAuditLog::query()->where('action', 'feedback.answered')->count())->toBe(1);

    $item->user->forceFill(['email_verified_at' => now()])->save();
    $second = $send('Thank you');
    expect([$second['meta']['emailed'], $second['data']['answer_emailed'], $emailed()])->toBe([true, true, true])
        // They could read it all along.
        ->and($second['data']['answered_at'])->toBe($first['data']['answered_at'])
        ->and(lastAudit('feedback.answered')->changes)->toBe(['emailed' => true]);
    expect($send('Thank you')['meta']['emailed'])->toBeTrue();
    Notification::assertSentToTimes($item->user, FeedbackAnswered::class, 1);
    expect(AdminAuditLog::query()->where('action', 'feedback.answered')->count())->toBe(2);

    // It is about the last answer.
    $item->user->delete();
    expect($send('And more')['data']['answer_emailed'])->toBeFalse();
});
