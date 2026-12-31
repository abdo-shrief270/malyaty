<?php

namespace App\Modules\Ai\Testing;

use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Auth\Models\User;
use Closure;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Assert;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The Claude API for tests: it stands where the network is, so what the SDK really sends is checked.
 *
 *     $claude = FakeClaude::install();
 *     $claude->calls('record_transaction', [...])->says('Done');   // the answers, in this order
 *     expect($claude->requests[0]['messages'])->...
 */
final class FakeClaude implements ClientInterface
{
    /** @var list<array<string, mixed>> the bodies that were sent */
    public array $requests = [];

    /** @var list<array<string, string>> */
    public array $headers = [];

    /** @var list<array{int, array<string, mixed>}|class-string<Throwable>> */
    private array $answers = [];

    private int $ids = 0;

    /** What happens elsewhere while Claude is busy with a request. */
    public ?Closure $meanwhile = null;

    public static function install(User ...$agreed): self
    {
        config(['services.anthropic.key' => 'test-key']);
        $fake = new self;
        app()->bind(AiGateway::class, fn (): AiGateway => new AiGateway($fake, app(AiBudget::class)));
        foreach ($agreed as $user) {
            AiConsent::query()->create(['user_id' => $user->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
        }

        return $fake;
    }

    public function says(string $text, string $stopReason = 'end_turn'): self
    {
        return $this->answers([['type' => 'text', 'text' => $text]], $stopReason);
    }

    /** @param  array<string, mixed>  $data  the answer to a request with a schema */
    public function gives(array $data): self
    {
        return $this->says((string) json_encode($data));
    }

    /** @param  array<string, mixed>  $input */
    public function calls(string $tool, array $input = [], string $text = ''): self
    {
        return $this->callsAll([[$tool, $input]], $text);
    }

    /** @param  list<array{string, array<string, mixed>}>  $calls */
    public function callsAll(array $calls, string $text = ''): self
    {
        $blocks = $text === '' ? [] : [['type' => 'text', 'text' => $text]];
        foreach ($calls as [$tool, $input]) {
            $blocks[] = ['type' => 'tool_use', 'id' => 'toolu_'.(++$this->ids), 'name' => $tool, 'input' => $input === [] ? new \stdClass : $input];
        }

        return $this->answers($blocks, 'tool_use');
    }

    /** @param  list<array<string, mixed>>  $content */
    public function answers(array $content, string $stopReason): self
    {
        $this->answers[] = [200, [
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => (string) config('ai.model'), 'content' => $content,
            'stop_reason' => $stopReason, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 1000],
        ]];

        return $this;
    }

    public function fails(int $status = 400, string $type = 'invalid_request_error'): self
    {
        $this->answers[] = [$status, ['type' => 'error', 'error' => ['type' => $type, 'message' => 'Said by the test.']]];

        return $this;
    }

    /** @param  class-string<Throwable>  $how  what the HTTP client throws */
    public function timesOut(string $how = NetworkTimeoutException::class): self
    {
        $this->answers[] = $how;

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $request->getBody(), true);
        $this->requests[] = $body;
        $this->headers[] = array_change_key_case(array_map(fn (array $values) => implode(', ', $values), $request->getHeaders()));
        $answer = array_shift($this->answers);
        Assert::assertNotNull($answer, 'The Claude API was asked once more than the test has answers for.');
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        if (is_string($answer)) {
            throw new $answer('Said by the test.', $request);
        }

        return new Response($answer[0], ['Content-Type' => 'application/json'], (string) json_encode($answer[1]));
    }

    /** What the tool results of a request say, decoded where they are JSON. */
    public function toolResult(int $request, int $index = 0): mixed
    {
        $messages = $this->requests[$request]['messages'];
        $block = $messages[array_key_last($messages)]['content'][$index];
        Assert::assertSame('tool_result', $block['type']);

        return json_decode((string) $block['content'], true) ?? $block['content'];
    }
}
