<?php

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\AuditSubject;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Models\FeedbackVote;
use App\Modules\Feedback\Support\AppPage;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

require_once __DIR__.'/Helpers.php';

it('takes a message with where it came from', function () {
    $workspace = Tenants::workspace();
    // In production no superuser reads for the application.
    RestrictedDatabaseRole::assume();

    $response = appOf($workspace->owner)->withHeader('Accept-Language', 'ar')->postJson('/api/v1/feedback', [
        'kind' => 'bug', 'title' => "  The PDF\n does not open ", 'body' => "On my phone.\nEvery time.", 'workspace_id' => $workspace->id,
        'page' => '/en/app/invoices/01jabcdefghjkmnpqrstvwxyz0?client=Mona', 'platform' => 'ios', 'is_public' => true, 'status' => 'done', 'admin_note' => 'x',
    ])->assertCreated()->assertContract();

    expect($response->json('data'))->toMatchArray([
        'kind' => 'bug', 'title' => 'The PDF does not open', 'body' => "On my phone.\nEvery time.", 'status' => 'new', 'is_public' => false, 'votes' => 0, 'answer' => null,
    ]);
    $item = FeedbackItem::query()->sole();
    expect($item->only(['user_id', 'workspace_id', 'page', 'platform', 'locale', 'admin_note']))->toBe([
        'user_id' => $workspace->owner_id, 'workspace_id' => $workspace->id, 'page' => '/app/invoices/:id', 'platform' => 'web', 'locale' => 'ar', 'admin_note' => null,
    ]);
});

it('knows by itself that it was written on a phone', function () {
    $token = deviceTokenOf(User::factory()->create());
    Auth::forgetGuards();
    $this->withToken($token)->postJson('/api/v1/feedback', ['kind' => 'other', 'title' => 'Thank you'])->assertCreated()->assertContract();

    expect(FeedbackItem::query()->sole()->only(['platform', 'workspace_id', 'page', 'body']))->toBe(['platform' => 'android', 'workspace_id' => null, 'page' => null, 'body' => null]);
});

it('keeps the name of a page and nothing else of it', function (string $path, string $page) {
    expect(AppPage::clean($path))->toBe($page);
})->with([
    ['/app/settings/two-factor#codes', '/app/settings/two-factor'], ['/ar/app', '/app'], ['/', '/'], ['?a=1', '/'],
    ['/app/reports/2026-12', '/app/reports/:id'], ['/invites/aGVsbG8gd29ybGQtMTIzNDU2', '/invites/:id'],
    ['/app/'.str_repeat('abcdefgh', 5), '/app/:id'], ['/app/contacts/Mona%20Adel', '/app/contacts/:id'], ["/app/x\n", '/app/:id'],
    [str_repeat('/app', 50), str_repeat('/app', 25)],
]);

it('refuses what it cannot keep', function (array $fields, string $field) {
    appOf(User::factory()->create())->postJson('/api/v1/feedback', ['kind' => 'idea', 'title' => 'An idea', ...$fields])->assertValidationFailed([$field])->assertContract();
    expect(FeedbackItem::query()->count())->toBe(0);
})->with([
    'no kind' => [['kind' => null], 'kind'], 'another kind' => [['kind' => 'praise'], 'kind'], 'a list of kinds' => [['kind' => ['idea']], 'kind'],
    'no title' => [['title' => ''], 'title'], 'a short title' => [['title' => ' a  '], 'title'], 'a long title' => [['title' => str_repeat('a', 121)], 'title'],
    'a list for a title' => [['title' => ['a']], 'title'], 'a null byte in the title' => [['title' => "abc\0d"], 'title'],
    'a long body' => [['body' => str_repeat('a', 2001)], 'body'], 'a null byte in the body' => [['body' => "a\0b"], 'body'],
    'a page of elsewhere' => [['page' => 'https://evil.test/app'], 'page'], 'no id' => [['workspace_id' => "a\0"], 'workspace_id'],
]);

it('takes no workspace the person is not in, whether it is there or not', function () {
    $user = User::factory()->create();
    $others = Tenants::workspace();
    $suspended = Tenants::workspace();
    Tenants::member($suspended, user: $user);
    Tenants::within($suspended, fn () => WorkspaceMember::query()->where('user_id', $user->id)->update(['status' => WorkspaceMember::SUSPENDED]));
    $closed = Tenants::workspace($user);
    $closed->delete();

    $messages = collect([$others->id, $suspended->id, $closed->id, '01jabcdefghjkmnpqrstvwxyz0'])->map(fn (string $id) => appOf($user)
        ->postJson('/api/v1/feedback', ['kind' => 'bug', 'title' => 'Hello', 'workspace_id' => $id])->assertValidationFailed(['workspace_id'])->json('error.details.fields'));
    expect($messages->unique())->toHaveCount(1)->and(FeedbackItem::query()->count())->toBe(0);
});

it('takes ten a day from one person', function () {
    $user = User::factory()->create();
    $send = fn (User $by) => appOf($by)->postJson('/api/v1/feedback', ['kind' => 'other', 'title' => 'Again']);
    foreach (range(1, 10) as $ignored) {
        // What is refused for another reason does not count, and deleting does not give one back.
        appOf($user)->postJson('/api/v1/feedback', ['kind' => 'other'])->assertUnprocessable();
        appOf($user)->deleteJson('/api/v1/feedback/'.$send($user)->assertCreated()->json('data.id'))->assertNoContent();
    }

    $send($user)->assertApiError(429, 'rate_limited')->assertContract();
    $send(User::factory()->create())->assertCreated();
    $this->travel(25)->hours();
    $send($user)->assertCreated();
});

it('shows a person their own messages with the answer, and nobody else\'s', function () {
    $user = User::factory()->create();
    $first = messageOf($user, ['answer' => 'Fixed, thank you.', 'answered_at' => now(), 'status' => 'done', 'admin_note' => 'Secret note']);
    $second = messageOf($user, ['kind' => 'idea', 'is_public' => true]);
    messageOf();
    ideaOf();

    $response = appOf($user)->getJson('/api/v1/feedback')->assertOk()->assertContract();
    expect($response->json('data.*.id'))->toBe([$second->id, $first->id])
        ->and($response->json('data.1'))->toMatchArray(['status' => 'done', 'answer' => 'Fixed, thank you.'])
        ->and($response->json('data.1.answered_at'))->not->toBeNull()
        ->and($response->getContent())->not->toContain('note');
    expect(appOf($user)->getJson('/api/v1/feedback?scope=mine&limit=1&cursor='.appOf($user)->getJson('/api/v1/feedback?limit=1')->json('meta.next_cursor'))->assertOk()->json('data.*.id'))->toBe([$first->id]);
    appOf($user)->getJson('/api/v1/feedback?scope=all')->assertValidationFailed(['scope'])->assertContract();
    appOf($user)->getJson('/api/v1/feedback?scope[]=mine')->assertValidationFailed(['scope']);
});

it('shows everybody the public ideas only, most wanted first, and not whose they are', function () {
    $author = User::factory()->create(['name' => 'Karim Unmistakable', 'email' => 'karim@example.test']);
    $workspace = Tenants::workspace($author, ['name' => 'Secret workspace']);
    $few = ideaOf(votes: 1);
    $many = ideaOf($author, votes: 3);
    $many->update(['body' => 'We share a salary.', 'answer' => 'Secret answer', 'answered_at' => now(), 'admin_note' => 'Secret note', 'workspace_id' => $workspace->id, 'page' => '/app/secret', 'status' => 'planned']);
    $alsoFew = ideaOf(votes: 1);
    $hidden = messageOf($author, ['kind' => 'idea', 'title' => 'Secret idea']);
    messageOf($author, ['title' => 'Secret problem']);

    $reader = User::factory()->create();
    $response = appOf($reader)->getJson('/api/v1/feedback?scope=ideas')->assertOk()->assertContract();
    expect($response->json('data.*.id'))->toBe([$many->id, $alsoFew->id, $few->id])
        ->and($response->json('data.0'))->toBe([
            'id' => $many->id, 'kind' => 'idea', 'title' => $many->title, 'body' => 'We share a salary.', 'status' => 'planned', 'votes' => 3, 'has_voted' => false, 'is_mine' => false,
        ]);
    foreach (['Secret', 'secret', 'Karim', 'karim@', $author->id, $workspace->id, $hidden->id] as $private) {
        expect($response->getContent())->not->toContain($private);
    }
});

it('pages through the ideas, also where votes are equal', function () {
    foreach ([2, 1, 1, 1, 0] as $votes) {
        ideaOf(votes: $votes);
    }
    $user = User::factory()->create();
    $seen = [];
    $cursor = '';
    do {
        $page = appOf($user)->getJson('/api/v1/feedback?scope=ideas&limit=2&cursor='.$cursor)->assertOk()->assertContract();
        $seen = [...$seen, ...$page->json('data')];
        $cursor = $page->json('meta.next_cursor') ?? '';
    } while ($cursor !== '');

    expect(array_column($seen, 'votes'))->toBe([2, 1, 1, 1, 0])->and(array_unique(array_column($seen, 'id')))->toHaveCount(5);
});

it('refuses a position in the ideas that was written by hand', function (array $position) {
    appOf(User::factory()->create())->getJson('/api/v1/feedback?scope=ideas&cursor='.(new Cursor($position))->encode())->assertValidationFailed(['cursor'])->assertContract();
})->with([
    'words for votes' => [['votes_count' => 'many', 'feedback_items.id' => 'x']],
    'too many votes' => [['votes_count' => '99999999999999999999', 'feedback_items.id' => 'x']],
    'no votes' => [['votes_count' => '', 'feedback_items.id' => 'x']],
    'a position in the other list' => [['feedback_items.id' => 'x']],
]);

it('counts one vote for each person, and takes it back', function () {
    $author = User::factory()->create();
    $idea = ideaOf($author, votes: 2);
    $user = User::factory()->create();
    $url = "/api/v1/feedback/{$idea->id}/vote";

    appOf($user)->postJson($url)->assertOk()->assertContract()->assertJsonPath('data.votes', 3)->assertJsonPath('data.has_voted', true);
    appOf($user)->postJson($url)->assertOk()->assertJsonPath('data.votes', 3);
    // The author wants it too once they say so.
    appOf($author)->getJson('/api/v1/feedback?scope=ideas')->assertJsonPath('data.0.has_voted', false);
    appOf($author)->postJson($url)->assertOk()->assertJsonPath('data.votes', 4);
    appOf($author)->getJson('/api/v1/feedback')->assertJsonPath('data.0.votes', 4);

    appOf($user)->deleteJson($url)->assertOk()->assertContract()->assertJsonPath('data.votes', 3)->assertJsonPath('data.has_voted', false);
    appOf($user)->deleteJson($url)->assertOk()->assertJsonPath('data.votes', 3);
});

it('does not find an idea that is not public, one\'s own neither', function () {
    $user = User::factory()->create();
    $ids = [messageOf($user, ['kind' => 'idea'])->id, messageOf(null, ['kind' => 'idea'])->id, messageOf()->id, '01jabcdefghjkmnpqrstvwxyz0'];

    foreach ($ids as $id) {
        appOf($user)->postJson("/api/v1/feedback/{$id}/vote")->assertApiError(404, 'not_found')->assertContract();
        appOf($user)->deleteJson("/api/v1/feedback/{$id}/vote")->assertApiError(404, 'not_found')->assertContract();
    }
    expect(FeedbackVote::query()->count())->toBe(0);
});

it('lets a person take back what they sent, and nothing of others', function () {
    $user = User::factory()->create();
    $mine = ideaOf($user, votes: 2, title: 'My words');
    $entry = app(AdminAudit::class)->record(null, 'feedback.answered', new AuditSubject(AdminAudit::FEEDBACK, $mine->id, $mine->title));
    $theirs = ideaOf();

    appOf($user)->deleteJson('/api/v1/feedback/'.$theirs->id)->assertApiError(404, 'not_found')->assertContract();
    appOf($user)->deleteJson('/api/v1/feedback/'.$mine->id)->assertNoContent()->assertContract();
    appOf($user)->deleteJson('/api/v1/feedback/'.$mine->id)->assertApiError(404, 'not_found');

    expect(FeedbackItem::query()->pluck('id')->all())->toBe([$theirs->id])->and(FeedbackVote::query()->count())->toBe(0)
        ->and($entry->refresh()->subject_label)->toBeNull();
});

it('is refused to support that acts as the person', function () {
    $user = User::factory()->create();
    $idea = ideaOf($user);
    asSuperAdmin();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $user->id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();

    panel()->postJson('/api/v1/feedback', ['kind' => 'bug', 'title' => 'Not me'])->assertApiError(403, 'impersonation_forbidden');
    panel()->postJson("/api/v1/feedback/{$idea->id}/vote")->assertApiError(403, 'impersonation_forbidden');
    panel()->deleteJson('/api/v1/feedback/'.$idea->id)->assertApiError(403, 'impersonation_forbidden');
});

it('says the same things in both languages', function () {
    foreach (['mail', 'errors'] as $file) {
        $keys = fn (string $locale): array => array_keys(Arr::dot(require dirname(__DIR__)."/lang/{$locale}/{$file}.php"));
        expect($keys('ar'))->toBe($keys('en'));
    }
});
