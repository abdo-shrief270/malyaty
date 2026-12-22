<?php

namespace App\Modules\Currency\Feeds;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Frankfurter (frankfurter.dev): `GET /rates?base=USD[&date=YYYY-MM-DD]`, or `&from=YYYY-MM-DD&to=YYYY-MM-DD` for
 * every day of a range, answers a JSON array of `{ "date": "2024-01-15", "base": "USD", "quote": "EGP", "rate": 54.23 }`,
 * an error is `{ status, message }`, and a 503 may carry Retry-After.
 */
final class FrankfurterFeed implements RateFeed
{
    public function __construct(private readonly Factory $http, private readonly string $url, private readonly int $timeout) {}

    public function name(): string
    {
        return 'frankfurter';
    }

    public function rates(string $base, ?string $on = null): array
    {
        return $this->get(array_filter(['base' => $base, 'date' => $on]));
    }

    public function between(string $base, string $from, string $to): array
    {
        return $this->get(['base' => $base, 'from' => $from, 'to' => $to]);
    }

    /**
     * @param  array<string, string>  $query
     * @return list<FeedRate>
     */
    private function get(array $query): array
    {
        try {
            $response = $this->http->acceptJson()->timeout($this->timeout)->connectTimeout(min(10, $this->timeout))
                ->get(rtrim($this->url, '/').'/rates', $query);
        } catch (Throwable $e) {
            throw new RateFeedUnavailable('Frankfurter could not be reached: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful()) {
            $message = $response->json('message');

            throw new RateFeedUnavailable(
                "Frankfurter answered {$response->status()}".(is_string($message) ? ': '.mb_substr($message, 0, 200) : '.'),
                self::retryAfter($response),
                new RequestException($response),
            );
        }

        $rows = json_decode(self::quoteNumbers($response->body()), true);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RateFeedUnavailable('Frankfurter answered something that is not a list of rates.');
        }

        $text = fn (mixed $row, string $field): string => is_array($row) && is_string($row[$field] ?? null) ? $row[$field] : '';

        return array_map(fn (mixed $row) => new FeedRate($text($row, 'date'), $text($row, 'base'), $text($row, 'quote'), $text($row, 'rate')), $rows);
    }

    /**
     * Turns every number of a JSON text into a string, so decoding it does not make a float of it. Strings are matched
     * first and left alone, whatever is written inside them.
     */
    private static function quoteNumbers(string $json): string
    {
        return (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*+"(*SKIP)(*FAIL)|-?\d++(?:\.\d++)?(?:[eE][+-]?\d++)?/s', '"$0"', $json);
    }

    /** Retry-After is a number of seconds or a date. */
    private static function retryAfter(Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $at = strtotime($value);

        return $at === false ? null : max(0, $at - Carbon::now()->getTimestamp());
    }
}
