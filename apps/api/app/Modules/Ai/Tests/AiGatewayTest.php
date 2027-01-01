<?php

use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Support\AiFailed;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Ai\Support\AiRequest;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Auth\Models\User;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->ask = fn (array $with = []) => app(AiGateway::class)->ask(new AiRequest(...['kind' => 'assistant', 'userId' => $this->user->id, 'workspaceId' => null,
        'system' => 'Be short.', 'messages' => [['role' => 'user', 'content' => 'Hello']], ...$with]));
});

it('asks the Claude API and notes what it used, not what was said', function () {
    $claude = FakeClaude::install()->says('Hi there');

    expect(($this->ask)()->text)->toBe('Hi there');

    expect($claude->headers[0])->toHaveKey('authorization', 'Bearer test-key')
        ->and($claude->headers[0]['anthropic-beta'])->toContain('server-side-fallback-2026-07-01')
        ->and($claude->requests[0])->toMatchArray([
            'model' => 'claude-opus-5-6', 'fallbacks' => 'default', 'output_config' => ['effort' => 'low'],
            'system' => [['type' => 'text', 'text' => 'Be short.', 'cache_control' => ['type' => 'ephemeral']]],
            'messages' => [['role' => 'user', 'content' => 'Hello']],
        ])
        ->and($claude->requests[0])->not->toHaveKeys(['tools', 'temperature', 'thinking', 'tool_choice']);

    $job = AiJob::query()->sole();
    expect($job->getAttributes())->toMatchArray(['user_id' => $this->user->id, 'workspace_id' => null, 'kind' => 'assistant', 'status' => 'done', 'error' => null,
        'model' => 'claude-opus-5-6', 'input_tokens' => 1100, 'output_tokens' => 50])
        // 100 × $4 + 1000 × $0.20 + 50 × $20, for a million.
        ->and($job->cost_micros)->toBe(1600)
        ->and(json_encode($job->getAttributes()))->not->toContain('Hello')->not->toContain('Hi there');
});

it('passes tools and gives back what the model wants to be run', function () {
    $claude = FakeClaude::install()->calls('list_accounts', ['currency' => 'EGP'], 'Let me look.')->calls('list_accounts');
    $tools = [['name' => 'list_accounts', 'description' => 'The accounts.', 'inputSchema' => ['type' => 'object', 'properties' => ['currency' => ['type' => 'string']]]]];

    $reply = ($this->ask)(['tools' => $tools]);
    expect($reply->text)->toBe('Let me look.')
        ->and($reply->toolCalls)->toBe([['id' => 'toolu_1', 'name' => 'list_accounts', 'input' => ['currency' => 'EGP']]])
        ->and($claude->requests[0]['tools'][0])->toHaveKeys(['name', 'description', 'input_schema']);

    // Sent back as it came, with the result.
    ($this->ask)(['tools' => $tools, 'messages' => [
        ['role' => 'user', 'content' => 'Hello'],
        ['role' => 'assistant', 'content' => $reply->content],
        ['role' => 'user', 'content' => [['type' => 'tool_result', 'toolUseID' => 'toolu_1', 'content' => '[]']]],
    ]]);
    expect($claude->requests[1]['messages'][1]['content'][1])->toMatchArray(['type' => 'tool_use', 'id' => 'toolu_1', 'input' => ['currency' => 'EGP']])
        ->and($claude->requests[1]['messages'][2]['content'][0])->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '[]']);
});

it('asks for an answer that fits a schema', function () {
    $schema = ['type' => 'object', 'properties' => ['purpose' => ['type' => ['string', 'null']]], 'required' => ['purpose'], 'additionalProperties' => false];
    $claude = FakeClaude::install()->gives(['purpose' => 'personal']);

    expect(($this->ask)(['schema' => $schema])->json())->toBe(['purpose' => 'personal'])
        ->and($claude->requests[0]['output_config']['format'])->toBe(['type' => 'json_schema', 'schema' => $schema]);
});

it('fails in three ways, and never with what was sent', function (Closure $answer, string $reason, string $noted) {
    $answer(FakeClaude::install());

    try {
        ($this->ask)();
        $this->fail('It answered.');
    } catch (AiFailed $e) {
        expect($e->reason)->toBe($reason)->and($e->getMessage())->not->toContain('Said by the test');
    }
    // An answer with an error costs nothing. One that is cut off or declined used what it used.
    expect(AiJob::query()->sole())->status->toBe('failed')->error->toBe($noted)->cost_micros->toBe(is_numeric($noted) ? 0 : 1600);
})->with([
    'declined' => [fn (FakeClaude $c) => $c->says('', 'refusal'), 'refused', 'refusal'],
    'cut off' => [fn (FakeClaude $c) => $c->says('I was', 'max_tokens'), 'too_long', 'max_tokens'],
    'does not fit the schema' => [fn (FakeClaude $c) => $c->says('{', 'schema_enforcement_failed'), 'unavailable', 'schema_enforcement_failed'],
    'wrong key' => [fn (FakeClaude $c) => $c->fails(401, 'authentication_error'), 'unavailable', '401'],
    'too large' => [fn (FakeClaude $c) => $c->fails(413, 'request_too_large'), 'too_long', '413'],
]);

it('tries once more when the failure may pass', function () {
    $claude = FakeClaude::install()->fails(529, 'overloaded_error')->says('Here I am');

    expect(($this->ask)()->text)->toBe('Here I am')->and($claude->requests)->toHaveCount(2)->and(AiJob::query()->count())->toBe(1);
});

it('knows a timeout from other failures, and does not wait twice for one', function (string $how, int $times) {
    $claude = FakeClaude::install();
    foreach (range(1, $times) as $ignored) {
        $claude->timesOut($how);
    }

    expect($this->ask)->toThrow(fn (AiFailed $e) => expect($e->reason)->toBe('unavailable')->and($e->getMessage())->not->toContain('Said by the test'))
        ->and($claude->requests)->toHaveCount($times)
        ->and(AiJob::query()->sole())->status->toBe('failed')->error->toBe('timeout')
        // What Claude did until then is paid for, and nobody said how much it was.
        ->cost_micros->toBeNull();
})->with([
    'no answer' => [NetworkTimeoutException::class, 1],
    // Found out in seconds, so it is tried again.
    'no connection' => [ConnectTimeoutException::class, 2],
]);

it('does not know what a call cost that was lost on the way, or timed out over there', function (Closure $answer) {
    $answer(FakeClaude::install());

    expect($this->ask)->toThrow(AiFailed::class)->and(AiJob::query()->sole()->cost_micros)->toBeNull();
})->with([
    'the connection broke' => [fn (FakeClaude $c) => $c->timesOut(NetworkException::class)->timesOut(NetworkException::class)],
    'gateway timeout' => [fn (FakeClaude $c) => $c->fails(504, 'timeout_error')->fails(504, 'timeout_error')],
]);

it('asks nobody without a key', function () {
    config(['services.anthropic.key' => null]);

    expect(fn () => ($this->ask)())->toThrow(AiFailed::class)->and(AiJob::query()->count())->toBe(0);
});
