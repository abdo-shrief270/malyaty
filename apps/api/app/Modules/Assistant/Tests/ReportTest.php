<?php

use App\Modules\Assistant\Models\Insight;
use App\Modules\Assistant\Models\Message;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Feedback\Actions\SendFeedback;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/Helpers.php';

// Somebody says that Claude wrote something offensive or wrong: its words go to the panel, and nobody else's.

beforeEach(function () {
    chatting($this);
    $this->report = fn (array $data, $as = null, $in = null) => api($this, $as, $in)->postJson('/api/v1/assistant/reports', ['reason' => 'offensive', ...$data]);
    $this->answer = function (): string {
        $this->claude->says('You are bad with money.');

        return say($this, 'My secret question')['id'];
    };
});

it('sends what Claude wrote to us, with the reason and the note', function () {
    $id = ($this->answer)();
    ($this->report)(['message_id' => strtoupper($id), 'note' => " That hurt.\n"])->assertNoContent()->assertContract();

    $sent = FeedbackItem::query()->sole();
    expect($sent->only(['user_id', 'workspace_id', 'kind', 'title', 'body', 'page', 'status', 'is_public']))->toBe([
        'user_id' => $this->owner->id, 'workspace_id' => $this->workspace->id, 'kind' => 'bug', 'title' => 'Claude wrote something offensive or harmful',
        'body' => "That hurt.\n\nClaude wrote:\nYou are bad with money.", 'page' => '/app/assistant', 'status' => 'new', 'is_public' => false,
    ])->and($sent->body)->not->toContain('secret');

    // It is among their own messages, and stays when the chat is gone.
    Tenants::within($this->workspace, fn () => Message::query()->findOrFail($id)->conversation->delete());
    api($this)->getJson('/api/v1/feedback')->assertOk()->assertJsonPath('data.0.id', $sent->id);
});

it('sends what Claude wrote about a month', function () {
    Tenants::within($this->workspace, fn () => Insight::query()->create(['user_id' => $this->owner->id, 'month' => '2026-12', 'ask_id' => strtolower((string) Str::ulid()), 'status' => 'done', 'headline' => 'A poor month.',
        'points' => [['tone' => 'watch', 'title' => 'Food', 'text' => 'Far too much.', 'amount' => null]], 'asked_at' => now(), 'written_at' => now()]));
    ($this->report)(['month' => '2026-12', 'reason' => 'wrong'])->assertNoContent();

    expect(FeedbackItem::query()->sole()->only(['title', 'body', 'page']))->toBe(['title' => 'Claude wrote something wrong', 'body' => "Claude wrote:\nA poor month.\nFood: Far too much.", 'page' => '/app']);
    ($this->report)(['month' => '2026-11'])->assertNotFound();
    $other = Tenants::member($this->workspace, Role::ADMIN);
    ($this->report)(['month' => '2026-12'], $other)->assertNotFound();
});

it('takes only an answer of Claude in a chat of their own', function () {
    $id = ($this->answer)();
    $question = Tenants::within($this->workspace, fn () => Message::query()->where('role', Message::USER)->sole()->id);
    $empty = Tenants::within($this->workspace, fn () => Message::query()->create(['conversation_id' => Message::query()->findOrFail($id)->conversation_id, 'role' => Message::ASSISTANT, 'content' => '', 'status' => Message::FAILED])->id);
    foreach ([$question, $empty, '01jabcdefghjkmnpqrstvwxyz0'] as $wrong) {
        ($this->report)(['message_id' => $wrong])->assertNotFound();
    }
    ($this->report)(['message_id' => $id], Tenants::member($this->workspace, Role::ADMIN))->assertNotFound();
    $elsewhere = Tenants::workspace($this->owner);
    Features::enable($elsewhere, 'assistant');
    ($this->report)(['message_id' => $id], in: $elsewhere)->assertNotFound();
    ($this->report)(['message_id' => $id], Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['accounts.view'])))->assertForbidden();
    expect(FeedbackItem::query()->count())->toBe(0);
});

it('says what is missing, and stops after the ten of a day', function () {
    $id = ($this->answer)();
    ($this->report)([])->assertValidationFailed(['message_id', 'month']);
    ($this->report)(['message_id' => $id, 'month' => '2026-12'])->assertValidationFailed(['message_id']);
    ($this->report)(['message_id' => $id, 'reason' => 'bored'])->assertValidationFailed(['reason']);
    ($this->report)(['message_id' => $id, 'note' => str_repeat('a', 501)])->assertValidationFailed(['note']);
    for ($sent = 0; $sent < SendFeedback::A_DAY; $sent++) {
        ($this->report)(['message_id' => $id])->assertNoContent();
    }
    ($this->report)(['message_id' => $id])->assertStatus(429);
});

it('keeps a long answer short, and takes out what a screen does not show', function () {
    $id = ($this->answer)();
    Tenants::within($this->workspace, fn () => Message::query()->whereKey($id)->update(['content' => "One\ttwo\n".str_repeat('م', 4000)]));
    api($this)->withHeader('Accept-Language', 'ar')->postJson('/api/v1/assistant/reports', ['message_id' => $id, 'reason' => 'other'])->assertNoContent();
    $sent = FeedbackItem::query()->sole();
    expect($sent->title)->toBe('عن رد من Claude')->and($sent->body)->toStartWith("كتب Claude:\nOne two\nم")->toEndWith('…')->and(mb_strlen($sent->body))->toBeLessThanOrEqual(2000);
});
