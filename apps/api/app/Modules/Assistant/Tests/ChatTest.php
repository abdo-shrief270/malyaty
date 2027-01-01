<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Assistant\Jobs\AnswerMessageJob;
use App\Modules\Assistant\Models\Conversation;
use App\Modules\Assistant\Models\Message;
use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => chatting($this));

function creditsUsed(object $test): int
{
    return api($test)->getJson('/api/v1/me/capabilities')->json('limits.ai_credits.used');
}

it('answers a message', function () {
    $this->claude->says('You have 1,000 pounds in Cash.');

    $message = say($this, 'How much do I have?');

    expect($message)->toMatchArray(['role' => 'assistant', 'status' => 'done', 'content' => 'You have 1,000 pounds in Cash.', 'actions' => [], 'figure' => null])
        ->and(creditsUsed($this))->toBe(1)
        ->and(AiJob::query()->sole()->getAttributes())->toMatchArray(['kind' => 'assistant', 'workspace_id' => $this->workspace->id, 'user_id' => $this->owner->id]);
});

it('tells Claude what is true now, apart from the words of the member', function () {
    $this->claude->says('Hello');
    say($this, 'Hi');

    [$context, $text] = $this->claude->requests[0]['messages'][0]['content'];
    expect($text['text'])->toBe('Hi')
        ->and($context['text'])->toContain('"base_currency":"EGP"')->toContain('"balance":"1000.00 EGP"')->toContain($this->cash->id)->toContain('Groceries')
        ->and($this->claude->requests[0]['system'][0]['text'])->not->toContain($this->cash->id);
});

it('reads through the API as the member, and answers with figures', function () {
    Transactions::expense($this->workspace, $this->cash, 4550, ['description' => 'Bread']);
    $this->claude->calls('find_transactions', ['search' => 'bread', 'type' => 'expense', 'from' => '2020-01-01'])
        ->calls('show_answer', ['say' => 'You spent 45.50 on bread.', 'title' => 'Bread', 'amount' => '45.50', 'currency' => 'EGP',
            'rows' => [['label' => 'Bread', 'detail' => 'Today', 'amount' => '45.50', 'currency' => 'EGP']], 'suggestions' => ['And last month?']]);

    $message = say($this, 'How much was the bread?');

    expect($this->claude->toolResult(1)['data'][0])->toMatchArray(['amount' => '45.50 EGP', 'description' => 'Bread'])->not->toHaveKey('can')
        ->and($message)->toMatchArray(['content' => 'You spent 45.50 on bread.', 'suggestions' => ['And last month?'], 'figure' => [
            'title' => 'Bread', 'amount' => ['amount' => 4550, 'currency' => 'EGP'], 'rows' => [['label' => 'Bread', 'detail' => 'Today', 'amount' => ['amount' => 4550, 'currency' => 'EGP']]],
        ]])
        ->and(creditsUsed($this))->toBe(1);
});

it('runs every tool that finds something', function (string $tool, array $input) {
    $this->claude->calls($tool, $input)->says('There.');

    expect(say($this)['status'])->toBe('done')
        ->and($this->claude->requests[1]['messages'][2]['content'][0])->not->toHaveKey('is_error');
})->with([
    ['money_report', ['report' => 'by_category', 'from' => '2026-12-01', 'to' => '2026-12-31', 'type' => 'income']],
    ['money_report', ['report' => 'over_time', 'from' => '2026-01-01', 'to' => '2026-12-31', 'type' => 'expense', 'interval' => 'month']],
    ['money_report', ['report' => 'cash_flow', 'from' => '2026-12-01', 'to' => '2026-12-31', 'interval' => 'week']],
    ['list_contacts', ['search' => 'Delta', 'role' => 'client']],
    ['list_dues', ['direction' => 'receivable', 'only_overdue' => true]],
    ['list_dues', ['include_closed' => true]],
    ['list_scheduled', ['direction' => 'outflow']],
    ['list_scheduled', ['days' => true, 'from' => '2026-12-01', 'to' => '2027-01-31']],
    ['list_features', []],
    ['find_transactions', []],
]);

it('keeps a private account of another member from Claude', function () {
    $member = Tenants::member($this->workspace);
    AiConsent::query()->create(['user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $secret = Accounts::make($this->workspace, ['name' => 'Hidden box', 'visibility' => 'private'], 777700, as: $this->owner);
    Transactions::expense($this->workspace, $secret, 100, ['description' => 'Secret present'], as: $this->owner);

    $this->claude->calls('find_transactions')->calls('change_account', ['account_id' => $secret->id, 'name' => 'Mine'])->says('Nothing there.');
    say($this, 'What is there?', $member);

    expect(json_encode($this->claude->requests))->not->toContain('Hidden box')->not->toContain('Secret present')->not->toContain('7777')
        ->and($this->claude->toolResult(2))->toMatchArray(['code' => 'not_found']);
});

it('offers a viewer only what they may do', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    AiConsent::query()->create(['user_id' => $viewer->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $this->claude->calls('record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '5'])->says('You cannot save here.');

    $message = say($this, 'I paid 5', $viewer);

    expect(array_column($this->claude->requests[0]['tools'], 'name'))->toBe(['find_transactions', 'money_report', 'list_contacts', 'list_dues', 'list_scheduled', 'list_features', 'list_loans', 'list_shared_expenses', 'list_budgets', 'list_goals',
        'look_ahead', 'what_is_coming', 'what_if', 'show_answer'])
        ->and($this->claude->toolResult(1))->toMatchArray(['code' => 'forbidden'])
        ->and($message['actions'])->toBe([]);
});

it('answers a role that may not look at the workspace', function () {
    $role = Tenants::role($this->workspace, 'Helper', ['assistant.view', 'accounts.view']);
    $helper = Tenants::member($this->workspace, $role);
    AiConsent::query()->create(['user_id' => $helper->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    api($this, $helper)->getJson("/api/v1/workspaces/{$this->workspace->id}")->assertApiError(403, 'forbidden');
    $this->claude->says('Hello');

    expect(say($this, 'Hi', $helper))->toMatchArray(['status' => 'done', 'content' => 'Hello'])
        ->and($this->claude->requests[0]['messages'][0]['content'][0]['text'])
        ->toContain('"workspace":{"name":"Test workspace","persona":"essentials","base_currency":"EGP","country":"EG","timezone":"Africa/Cairo"}')
        ->toContain($this->cash->id)->not->toContain('"categories"');
});

it('changes the settings for a role that may do that and not look at them', function () {
    $keeper = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Keeper', ['assistant.view', 'tenancy.manage']));
    AiConsent::query()->create(['user_id' => $keeper->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $this->claude->calls('change_settings', ['name' => 'Studio']);

    [$action] = say($this, 'Call it Studio', $keeper)['actions'];
    expect(rows($action['card']))->toBe(['Name' => ['Test workspace', 'Studio']])->and($this->workspace->refresh()->name)->toBe('Test workspace');
    confirm($this, $action['id'], $keeper)->assertOk();
    expect($this->workspace->refresh()->name)->toBe('Studio');
});

it('goes on in the same chat, with what was said before', function () {
    $this->claude->says('Hello')->says('Still here');
    $id = api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->json('data.id');

    api($this)->postJson("/api/v1/assistant/conversations/{$id}/messages", ['text' => 'Are you there?'])->assertOk()->assertContract()
        ->assertJsonPath('data.messages.*.content', ['Hi', 'Hello', 'Are you there?', 'Still here']);

    $sent = $this->claude->requests[1]['messages'];
    expect(array_column($sent, 'role'))->toBe(['user', 'assistant', 'user'])->and($sent[0]['content'])->toBe('Hi')->and($sent[1]['content'])->toBe('Hello');
});

it('sends nothing before the member agreed, and forgets everything when they take it back', function () {
    $this->claude->says('Hello');
    say($this, 'Hi');
    $elsewhere = Tenants::workspace($this->owner);
    $this->claude->says('Hello');
    api($this, in: $elsewhere)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertCreated();

    $this->actingAs($this->owner)->deleteJson('/api/v1/me/ai/consent')->assertOk();

    foreach ([$this->workspace, $elsewhere] as $workspace) {
        expect(Tenants::within($workspace, fn () => Conversation::query()->count() + Message::query()->count()))->toBe(0);
    }
    api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertApiError(403, 'ai_consent_required')->assertContract();
    expect($this->claude->requests)->toHaveCount(2);
});

it('asks Claude nothing more once the chat is gone', function (string $table) {
    $this->claude->calls('list_accounts');
    $this->claude->meanwhile = fn () => Tenants::within($this->workspace, fn () => DB::table($table)->delete());

    api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi']);

    expect($this->claude->requests)->toHaveCount(1)
        ->and(Tenants::within($this->workspace, fn () => Message::query()->count()))->toBe(0);
})->with(['the chat' => 'assistant_conversations', 'the agreement' => 'ai_consents']);

it('writes once for the same key, and keeps nothing of a chat that is deleted', function () {
    $this->claude->says('Hello')->says('Fine');
    $send = fn (string $path, string $text, string $key = 'one') => api($this)->withHeader('Idempotency-Key', $key)->postJson("/api/v1/assistant/conversations{$path}", ['text' => $text]);

    $id = $send('', 'Unmistakable')->assertCreated()->json('data.id');
    expect($send('', 'Unmistakable')->assertSuccessful()->assertContract()->json('data.id'))->toBe($id);
    $send('', 'Something else')->assertApiError(422, 'idempotency_key_reused');
    $send('', 'Hi', '')->assertApiError(422, 'validation_failed');
    // The same key in another place is another one.
    $send("/{$id}/messages", 'Unmistakable')->assertOk();
    $send("/{$id}/messages", 'Unmistakable')->assertOk()->assertJsonCount(4, 'data.messages');
    expect($this->claude->requests)->toHaveCount(2)->and(creditsUsed($this))->toBe(2);

    api($this)->deleteJson("/api/v1/assistant/conversations/{$id}")->assertNoContent();
    expect(DB::table('idempotency_keys')->count())->toBe(0);
});

it('gives the credit back when no answer comes', function () {
    $this->claude->fails(401, 'authentication_error');
    expect(say($this))->toMatchArray(['status' => 'failed', 'error' => 'unavailable', 'content' => '']);

    $this->claude->says('', 'refusal');
    expect(say($this))->toMatchArray(['status' => 'failed', 'error' => 'refused'])
        ->and(creditsUsed($this))->toBe(0);
});

it('stops when the plan has no messages left', function () {
    $this->claude->says('Hi');
    say($this);
    Tenants::within($this->workspace, fn () => DB::table('usage_counters')->where('metric', 'ai_credits')->update(['value' => 100]));

    api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertApiError(429, 'quota_exceeded')->assertContract();

    expect(Tenants::within($this->workspace, fn () => Conversation::query()->count()))->toBe(1);
});

it('takes one message at a time, and a lost answer does not block the chat', function () {
    Queue::fake();
    $id = api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertCreated()->assertJsonPath('data.messages.1.status', 'thinking')->json('data.id');
    Queue::assertPushed(AnswerMessageJob::class);

    api($this)->postJson("/api/v1/assistant/conversations/{$id}/messages", ['text' => 'Hello?'])->assertApiError(409, 'assistant_busy');

    $this->travel(3)->minutes();
    api($this)->getJson("/api/v1/assistant/conversations/{$id}")->assertOk()->assertContract()->assertJsonPath('data.messages.1.status', 'failed')->assertJsonPath('data.messages.1.error', 'unavailable');
    api($this)->postJson("/api/v1/assistant/conversations/{$id}/messages", ['text' => 'Hello?'])->assertOk();
});

it('gives up on a message whose job was stopped', function () {
    Queue::fake();
    $message = say($this);
    $job = Queue::pushed(AnswerMessageJob::class)->sole();
    expect(creditsUsed($this))->toBe(1);

    $job->failed(null);
    $job->failed(null);

    expect(creditsUsed($this))->toBe(0)
        ->and(Tenants::within($this->workspace, fn () => Message::query()->findOrFail($message['id'])->status))->toBe('failed');
});

it('answers nobody who left the workspace meanwhile', function () {
    $member = Tenants::member($this->workspace);
    AiConsent::query()->create(['user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    Queue::fake();
    $message = say($this, 'Hi', $member);
    $job = Queue::pushed(AnswerMessageJob::class)->sole();
    DB::table('workspace_members')->where('user_id', $member->id)->update(['status' => 'suspended']);

    Tenants::within($this->workspace, fn () => app()->call([$job, 'handle']));

    expect($this->claude->requests)->toBe([])
        ->and(Tenants::within($this->workspace, fn () => Message::query()->findOrFail($message['id'])->status))->toBe('failed');
});

it('sends and saves nothing more for a member who leaves while Claude answers', function (bool $isLast) {
    $member = Tenants::member($this->workspace);
    AiConsent::query()->create(['user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $isLast ? $this->claude->says('Unmistakable') : $this->claude->calls('find_transactions');
    $this->claude->meanwhile = fn () => DB::table('workspace_members')->where('user_id', $member->id)->update(['status' => 'suspended']);

    Queue::fake();
    $message = say($this, 'Hi', $member);
    Tenants::within($this->workspace, fn () => app()->call([Queue::pushed(AnswerMessageJob::class)->sole(), 'handle']));

    expect($this->claude->requests)->toHaveCount(1)
        ->and(Tenants::within($this->workspace, fn () => Message::query()->findOrFail($message['id'])->only(['status', 'content', 'error'])))->toBe(['status' => 'failed', 'content' => '', 'error' => 'unavailable'])
        ->and(creditsUsed($this))->toBe(0);
})->with(['before the next question' => false, 'before it is saved' => true]);

it('gives Claude the phone and the email of a contact only when it asks for that one', function () {
    $contact = api($this)->postJson('/api/v1/contacts', ['name' => 'Delta', 'is_client' => true, 'phone' => '01001234567', 'email' => 'pay@delta.example', 'notes' => 'Behind the station'])->assertCreated()->json('data');
    $this->claude->calls('list_contacts', ['search' => '0100123'])->calls('list_contacts', ['contact_id' => $contact['id']])->says('Here.');
    say($this, 'How do I reach Delta?');

    $listed = $this->claude->toolResult(1);
    expect($listed['data'][0])->toMatchArray(['id' => $contact['id'], 'name' => 'Delta', 'is_client' => true])->not->toHaveKeys(['phone', 'email', 'notes'])
        ->and($this->claude->toolResult(2)['data'])->toMatchArray(['phone' => '01001234567', 'email' => 'pay@delta.example', 'notes' => 'Behind the station']);
});

it('is full after sixty messages', function () {
    $this->claude->says('Hi');
    $id = api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->json('data.id');
    Tenants::within($this->workspace, function () use ($id) {
        foreach (range(2, 60) as $ignored) {
            Message::query()->create(['conversation_id' => $id, 'role' => 'user', 'content' => 'x', 'status' => 'done']);
        }
    });

    api($this)->postJson("/api/v1/assistant/conversations/{$id}/messages", ['text' => 'More'])->assertApiError(409, 'conversation_full');
});

it('shows a chat to nobody else', function () {
    $this->claude->says('Hi');
    $id = api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'My secret'])->json('data.id');
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $other = Tenants::workspace($this->owner);

    api($this, $admin)->getJson('/api/v1/assistant/conversations')->assertOk()->assertContract()->assertJsonPath('data', []);
    foreach ([[$admin, $this->workspace], [$this->owner, $other]] as [$user, $workspace]) {
        api($this, $user, $workspace)->getJson("/api/v1/assistant/conversations/{$id}")->assertNotFound();
        api($this, $user, $workspace)->deleteJson("/api/v1/assistant/conversations/{$id}")->assertNotFound();
        api($this, $user, $workspace)->postJson("/api/v1/assistant/conversations/{$id}/messages", ['text' => 'Hi'])->assertNotFound();
    }

    api($this)->getJson('/api/v1/assistant/conversations')->assertJsonPath('data.0.title', 'My secret')->assertJsonMissingPath('data.0.messages');
    api($this)->deleteJson("/api/v1/assistant/conversations/{$id}")->assertNoContent();
    api($this)->getJson("/api/v1/assistant/conversations/{$id}")->assertNotFound();
});

it('can be switched off for a workspace', function () {
    Tenants::within($this->workspace, fn () => app(SwitchModule::class)->disable('assistant'), $this->owner);

    api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertApiError(403, 'module_disabled');
});

it('says when there is no Claude', function () {
    config(['services.anthropic.key' => null]);

    api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertApiError(503, 'ai_unavailable')->assertContract();
    expect(creditsUsed($this))->toBe(0);
});

it('takes no message and no credit while Claude is stopped', function () {
    AiSettings::query()->create(['id' => 1, 'is_enabled' => false]);

    api($this)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertApiError(503, 'ai_paused')->assertContract();
    expect(creditsUsed($this))->toBe(0)->and(Tenants::within($this->workspace, fn () => Message::query()->count()))->toBe(0);
});

it('answers a message that was sent before as it did, also while Claude is stopped', function () {
    $this->claude->says('Hello')->says('Still here');
    $send = fn (string $path, string $text, string $key) => api($this)->withHeader('Idempotency-Key', $key)->postJson("/api/v1/assistant/conversations{$path}", ['text' => $text]);
    $id = $send('', 'Hi', 'one')->assertCreated()->json('data.id');
    $send("/{$id}/messages", 'Are you there?', 'two')->assertOk();
    AiSettings::query()->create(['id' => 1, 'is_enabled' => false]);

    expect($send('', 'Hi', 'one')->assertSuccessful()->assertContract()->json('data.id'))->toBe($id);
    $send("/{$id}/messages", 'Are you there?', 'two')->assertOk()->assertContract()->assertJsonCount(4, 'data.messages');
    $send('', 'Something else', 'one')->assertApiError(422, 'idempotency_key_reused');
    $send('', 'Hi', 'three')->assertApiError(503, 'ai_paused');
    expect($this->claude->requests)->toHaveCount(2)->and(creditsUsed($this))->toBe(2);
});

it('gives the credit back when Claude is stopped on the way', function () {
    $this->claude->calls('list_features');
    $this->claude->meanwhile = fn () => AiSettings::query()->create(['id' => 1, 'is_enabled' => false]);

    expect(say($this))->toMatchArray(['status' => 'failed', 'error' => 'paused', 'content' => ''])
        ->and($this->claude->requests)->toHaveCount(1)
        ->and(creditsUsed($this))->toBe(0);
});

it('checks the text', function () {
    api($this)->postJson('/api/v1/assistant/conversations', ['text' => ' '])->assertValidationFailed(['text']);
    api($this)->postJson('/api/v1/assistant/conversations', ['text' => str_repeat('a', 2001)])->assertValidationFailed(['text']);
});
