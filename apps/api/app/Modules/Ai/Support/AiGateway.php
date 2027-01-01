<?php

namespace App\Modules\Ai\Support;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Modules\Ai\Models\AiJob;
use Closure;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The only code that talks to the Claude API. It knows nothing of money: who asks brings the instructions, the messages and
 * the tools, checks that the user agreed (AiConsents) and takes a credit first. Every call leaves a row in `ai_jobs` with
 * what it used, and never what was said.
 */
final class AiGateway
{
    /** `ai_jobs.error` when no answer came in time. Other failures are the HTTP status, the stop reason or the name of the error. */
    public const string TIMEOUT = 'timeout';

    public function __construct(private readonly ClientInterface $http, private readonly AiBudget $budget) {}

    /** Whether there is a key. Without one nothing that needs it is offered. */
    public static function isConfigured(): bool
    {
        return is_string(config('services.anthropic.key')) && config('services.anthropic.key') !== '';
    }

    /** @throws AiFailed */
    public function ask(AiRequest $request): AiReply
    {
        if (! self::isConfigured()) {
            throw new AiFailed(AiFailed::UNAVAILABLE, 'There is no key for the Claude API.');
        }
        // Asked again here: it may have stopped since the user wrote.
        $this->budget->ensureOpen();

        try {
            $message = $this->send($request);
        } catch (AnthropicException|AiFailed $e) {
            $error = match (true) {
                $e instanceof APIStatusException => (string) $e->status,
                $e instanceof AiFailed, $e->getPrevious() instanceof ConnectTimeoutException => self::TIMEOUT,
                default => class_basename($e),
            };
            // An answer with an error is free. Without one, or when it took too long over there, nobody says what was used.
            $isFree = $e instanceof APIStatusException && ! in_array($e->status, [408, 504], true);
            $this->note($request, null, $error, $isFree ? 0 : null);
            // Without the error itself, whose message can repeat what was sent.
            report(new AiFailed(AiFailed::UNAVAILABLE, 'The Claude API answered: '.$error.($e instanceof APIStatusException ? ' '.$e->getType() : '')));

            throw new AiFailed($e instanceof APIStatusException && $e->status === 413 ? AiFailed::TOO_LONG : AiFailed::UNAVAILABLE);
        }

        $failure = match ($message->stopReason) {
            'end_turn', 'stop_sequence', 'tool_use' => null,
            'refusal' => AiFailed::REFUSED,
            'max_tokens', 'model_context_window_exceeded' => AiFailed::TOO_LONG,
            default => AiFailed::UNAVAILABLE,
        };
        $this->note($request, $message, $failure === null ? null : (string) $message->stopReason);
        if ($failure !== null) {
            throw new AiFailed($failure);
        }

        return self::reply($message);
    }

    private function send(AiRequest $request): BetaMessage
    {
        $client = new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: [
                'transporter' => $this->http,
                'maxRetries' => (int) config('ai.retries'),
                'middleware' => [self::giveUpOnTimeout(...)],
            ],
            openTelemetry: false,
        );

        return $client->beta->messages->create(
            maxTokens: (int) config('ai.max_tokens'),
            // @phpstan-ignore argument.type (plain arrays, checked by the API and the tests)
            messages: $request->messages,
            model: (string) config('ai.model'),
            // When the model declines, one that is made for that kind of question is asked, in the same call.
            fallbacks: 'default',
            // @phpstan-ignore argument.type (plain arrays, checked by the API and the tests)
            outputConfig: [
                'effort' => (string) config('ai.effort'),
                ...($request->schema === null ? [] : ['format' => ['type' => 'json_schema', 'schema' => $request->schema]]),
            ],
            // The tools come before it and are kept in the cache with it.
            system: [['type' => 'text', 'text' => $request->system, 'cacheControl' => ['type' => 'ephemeral']]],
            // @phpstan-ignore argument.type (plain arrays, checked by the API and the tests)
            tools: $request->tools === [] ? null : $request->tools,
            betas: ['server-side-fallback-2026-07-01'],
        );
    }

    /**
     * The SDK would ask again after a timeout. Whoever waits has waited long enough, and a second one would outlast the job
     * that asks, which then ends without a trace in `ai_jobs`. An exception that is not the HTTP client's ends it here.
     */
    private static function giveUpOnTimeout(RequestInterface $request, Closure $next): ResponseInterface
    {
        try {
            return $next($request);
        } catch (NetworkTimeoutException|ResponseTimeoutException) {
            throw new AiFailed(AiFailed::UNAVAILABLE, self::TIMEOUT);
        }
    }

    private static function reply(BetaMessage $message): AiReply
    {
        $text = [];
        $calls = [];
        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $text[] = trim($block->text);
            } elseif ($block instanceof BetaToolUseBlock && $message->stopReason === 'tool_use') {
                $input = json_decode((string) json_encode($block->input), true);
                $calls[] = ['id' => $block->id, 'name' => $block->name, 'input' => is_array($input) ? $input : []];
            }
        }

        return new AiReply(implode("\n\n", array_filter($text, fn (string $part) => $part !== '')), $message->content, $calls);
    }

    /** @param  int|null  $cost  of a call without an answer */
    private function note(AiRequest $request, ?BetaMessage $message, ?string $error, ?int $cost = null): void
    {
        $usage = $message?->usage;
        $model = $message === null ? (string) config('ai.model') : $message->model;
        $written = $usage->cacheCreationInputTokens ?? 0;
        $read = $usage->cacheReadInputTokens ?? 0;
        $input = $usage->inputTokens ?? 0;
        $output = $usage->outputTokens ?? 0;
        $prices = config('ai.prices.'.$model);

        try {
            AiJob::query()->create([
                'user_id' => $request->userId,
                'workspace_id' => $request->workspaceId,
                'kind' => $request->kind,
                'status' => $error === null ? AiJob::DONE : AiJob::FAILED,
                'model' => $model,
                'input_tokens' => $input + $written + $read,
                'output_tokens' => $output,
                // Dollars for a million tokens are millionths of a dollar for one. Writing to the cache costs a quarter more.
                'cost_micros' => $message !== null && is_array($prices) ? (int) round($input * $prices[0] + $written * $prices[0] * 1.25 + $read * $prices[2] + $output * $prices[1]) : $cost,
                'error' => $error === null ? null : mb_substr($error, 0, 100),
            ]);
        } catch (Throwable $e) {
            // The answer is there and paid for.
            report($e);
        }
        $this->budget->watch();
    }
}
