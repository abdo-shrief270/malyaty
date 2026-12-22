<?php

use App\Modules\Currency\Actions\UpdateExchangeRates;
use App\Modules\Currency\Feeds\FrankfurterFeed;
use App\Modules\Currency\Feeds\RateFeed;
use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Currency\Jobs\FetchExchangeRates;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
    $this->travelTo('2026-03-05 17:00:00');
    $this->answer = fn (string $json, int $status = 200, array $headers = []) => Http::fake(['api.frankfurter.dev/*' => Http::response($json, $status, $headers)]);
});

/** @return array<string, string> "2026-03-05 EGP" => rate, of the global rows */
function feedRows(): array
{
    return DB::table('exchange_rates')->whereNull('workspace_id')->orderBy('rate_on')->orderBy('quote')->get()
        ->mapWithKeys(fn ($row) => ["{$row->rate_on} {$row->quote}" => $row->rate])->all();
}

it('stores the rates of the feed for everybody', function () {
    RestrictedDatabaseRole::assume();
    ($this->answer)('[{"date":"2026-03-05","base":"USD","quote":"EGP","rate":54.23},{"date":"2026-03-04","base":"USD","quote":"KWD","rate":0.3071}]');

    expect(app(UpdateExchangeRates::class)->handle())->toBe(2)
        ->and(feedRows())->toBe(['2026-03-04 KWD' => '0.30710000', '2026-03-05 EGP' => '54.23000000'])
        ->and(DB::table('exchange_rates')->pluck('source')->unique()->all())->toBe(['frankfurter'])
        // Tenancy is on again afterwards, and nothing was bound.
        ->and(app(WorkspaceContext::class)->bypassing())->toBeFalse()
        ->and(DB::scalar("select current_setting('app.tenancy_bypass', true)"))->toBe('');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.frankfurter.dev/v2/rates?base=USD');
});

it('keeps every digit of a rate and rounds at the eighth decimal', function () {
    ($this->answer)('[{"date":"2026-03-05","base":"USD","quote":"IDR","rate":16234.123456785},{"date":"2026-03-05","base":"USD","quote":"IRR","rate":42000000.12345678},'
        .'{"date":"2026-03-05","base":"USD","quote":"KWD","rate":3.07E-1},{"date":"2026-03-05","base":"USD","quote":"JPY","rate":151}]');

    app(UpdateExchangeRates::class)->handle();

    expect(feedRows())->toBe([
        '2026-03-05 IDR' => '16234.12345679',
        '2026-03-05 IRR' => '42000000.12345678',
        '2026-03-05 JPY' => '151.00000000',
        '2026-03-05 KWD' => '0.30700000',
    ]);
});

it('asks for a day that was missed', function () {
    ($this->answer)('[{"date":"2026-02-27","base":"USD","quote":"EGP","rate":50.1},{"date":"2026-03-05","base":"USD","quote":"EUR","rate":0.9}]');

    $this->artisan('currency:fetch-rates', ['--date' => '2026-02-28'])->assertSuccessful();

    // A row of a later day than was asked for is not for us.
    expect(feedRows())->toBe(['2026-02-27 EGP' => '50.10000000']);
    Http::assertSent(fn (Request $request) => $request['base'] === 'USD' && $request['date'] === '2026-02-28');
});

it('refuses a date that is none, or is in the future', function (string $date) {
    $this->artisan('currency:fetch-rates', ['--date' => $date])->assertExitCode(2);
    Http::assertNothingSent();
})->with(['2026-02-30', 'today', '2026-03-06']);

it('updates a day that is fetched again', function () {
    Http::fake(['*' => Http::sequence()
        ->push('[{"date":"2026-03-05","base":"USD","quote":"EGP","rate":54.23},{"date":"2026-03-05","base":"USD","quote":"EUR","rate":0.9}]')
        ->push('[{"date":"2026-03-05","base":"USD","quote":"EGP","rate":54.5}]')]);

    app(UpdateExchangeRates::class)->handle();
    app(UpdateExchangeRates::class)->handle();

    expect(feedRows())->toBe(['2026-03-05 EGP' => '54.50000000', '2026-03-05 EUR' => '0.90000000']);
});

it('leaves out the rows it cannot use, stores the rest and logs it', function () {
    Log::spy();
    ($this->answer)(json_encode([
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'EGP', 'rate' => 54.23],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'EUR', 'rate' => 0],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'GBP', 'rate' => -0.8],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'KWD', 'rate' => null],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'AED', 'rate' => 0.000000001],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'SAR', 'rate' => 1.0e30],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'QAR', 'rate' => 'a lot'],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'XAU', 'rate' => 0.0003],
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'USD', 'rate' => 1],
        ['date' => '2026-03-05', 'base' => 'EUR', 'quote' => 'OMR', 'rate' => 0.4],
        ['date' => '2026-02-30', 'base' => 'USD', 'quote' => 'BHD', 'rate' => 0.376],
        ['date' => '2026-03-09', 'base' => 'USD', 'quote' => 'JOD', 'rate' => 0.709],
        ['quote' => 'JPY', 'rate' => 150],
        'nonsense',
        // Twice in one answer: the last one counts.
        ['date' => '2026-03-05', 'base' => 'USD', 'quote' => 'EGP', 'rate' => 54.24],
    ]));

    expect(app(UpdateExchangeRates::class)->handle())->toBe(1)
        ->and(feedRows())->toBe(['2026-03-05 EGP' => '54.24000000']);
    Log::shouldHaveReceived('log')->once()->withArgs(fn (string $level, string $message, array $context) => $level === 'warning'
        && $context['invalid'] === 12 && $context['unknown_currencies'] === ['XAU']);
});

it('names the currencies that are missing from the feed for days, and stores the rest', function () {
    RestrictedDatabaseRole::assume();
    Rates::feed('2026-02-20', ['SYP' => '13000', 'LBP' => '89500', 'EUR' => '0.9', 'JPY' => '150']);
    // Five days old: a long weekend.
    Rates::feed('2026-02-28', ['LBP' => '89500', 'EGP' => '50']);
    Log::spy();
    // The yen is there, but cannot be used.
    ($this->answer)('[{"date":"2026-03-05","base":"USD","quote":"EGP","rate":54.23},{"date":"2026-02-20","base":"USD","quote":"EUR","rate":0.9},{"date":"2026-03-05","base":"USD","quote":"JPY","rate":0}]');

    expect(app(UpdateExchangeRates::class)->handle())->toBe(2)->and(feedRows())->toHaveKey('2026-03-05 EGP');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['latest_rates'] === ['JPY' => '2026-02-20', 'SYP' => '2026-02-20']);

    // A day of the past says nothing about today.
    app(UpdateExchangeRates::class)->handle('2026-03-05');
    Log::shouldHaveReceived('warning')->once();
});

it('is quiet when only the usual few currencies are missing', function () {
    Rates::feed('2026-03-02', ['LBP' => '89500']);
    Log::spy();
    ($this->answer)('[{"date":"2026-03-05","base":"USD","quote":"EGP","rate":54.23}]');

    app(UpdateExchangeRates::class)->handle();

    Log::shouldNotHaveReceived('warning');
});

it('loads the history a month at a time', function () {
    Http::fake(fn (Request $request) => Http::response(match ($request['from']) {
        '2026-01-01' => '[{"date":"2026-01-01","base":"USD","quote":"EGP","rate":50},{"date":"2026-01-31","base":"USD","quote":"EGP","rate":51},{"date":"2026-02-01","base":"USD","quote":"EGP","rate":99}]',
        '2026-02-01' => '[]',
        '2026-03-04' => '[{"date":"2026-03-04","base":"USD","quote":"EGP","rate":53}]',
    }));

    $this->artisan('currency:fetch-rates', ['--from' => '2026-01-01'])->expectsOutputToContain('3 rate(s) stored')->assertSuccessful();
    // Again: the same rows.
    $this->artisan('currency:fetch-rates', ['--from' => '2026-01-01', '--to' => '2026-03-05'])->assertSuccessful();

    // The row after the end of its own request is not for us.
    expect(feedRows())->toBe(['2026-01-01 EGP' => '50.00000000', '2026-01-31 EGP' => '51.00000000', '2026-03-04 EGP' => '53.00000000']);
    Http::assertSentCount(6);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.frankfurter.dev/v2/rates?base=USD&from=2026-01-01&to=2026-01-31');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.frankfurter.dev/v2/rates?base=USD&from=2026-02-01&to=2026-03-03');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.frankfurter.dev/v2/rates?base=USD&from=2026-03-04&to=2026-03-05');
    Sleep::assertSleptTimes(4);
});

it('keeps what it has when the history breaks off, and says where to continue', function () {
    Http::fake(['*' => Http::sequence()
        ->push('[{"date":"2026-01-02","base":"USD","quote":"EGP","rate":50}]')
        ->push('{"status":503,"message":"busy"}', 503)]);

    $this->artisan('currency:fetch-rates', ['--from' => '2026-01-01', '--to' => '2026-02-28'])
        ->expectsOutputToContain('--from=2026-02-01 --to=2026-02-28')->assertFailed();

    expect(feedRows())->toBe(['2026-01-02 EGP' => '50.00000000']);
});

it('says so when there is no history at all', function () {
    ($this->answer)('[]');

    $this->artisan('currency:fetch-rates', ['--from' => '2026-03-01'])->assertFailed();
});

it('stores a full month of every currency', function () {
    $currencies = array_values(array_diff(array_keys(app(Currencies::class)->all()), ['USD']));
    $rows = [];
    foreach (range(1, 31) as $day) {
        foreach ($currencies as $code) {
            $rows[] = ['date' => sprintf('2026-01-%02d', $day), 'base' => 'USD', 'quote' => $code, 'rate' => 2];
        }
    }
    ($this->answer)((string) json_encode($rows));

    expect(app(UpdateExchangeRates::class)->between('2026-01-01', '2026-01-31'))->toBe(31 * 154)
        ->and(DB::table('exchange_rates')->count())->toBe(31 * 154);
});

it('refuses a range that is none', function (array $options) {
    $this->artisan('currency:fetch-rates', $options)->assertExitCode(2);
    Http::assertNothingSent();
})->with([
    'backwards' => [['--from' => '2026-02-02', '--to' => '2026-02-01']],
    'no first day' => [['--to' => '2026-02-01']],
    'an empty first day' => [['--from' => '']],
    'no date' => [['--from' => '2026-02-30']],
    'an end that is no date' => [['--from' => '2026-02-01', '--to' => 'today']],
    'too long ago' => [['--from' => '1999-12-31']],
    'into the future' => [['--from' => '2026-03-01', '--to' => '2026-03-06']],
    'a day and a range' => [['--date' => '2026-02-01', '--from' => '2026-02-01']],
]);

it('leaves the old rates when the feed fails', function (string $body, int $status) {
    Http::fake(['*' => Http::sequence()->push('[{"date":"2026-03-05","base":"USD","quote":"EGP","rate":54.23}]')->push($body, $status)]);
    app(UpdateExchangeRates::class)->handle();

    expect(fn () => app(UpdateExchangeRates::class)->handle())->toThrow(RateFeedUnavailable::class)
        ->and(feedRows())->toBe(['2026-03-05 EGP' => '54.23000000']);
})->with([
    'an error' => ['{"status":500,"message":"boom"}', 500],
    'not found' => ['{"status":404,"message":"not found"}', 404],
    'no JSON' => ['<html>maintenance</html>', 200],
    'an object' => ['{"rates":{"EGP":54.23}}', 200],
    'an empty list' => ['[]', 200],
    'nothing usable' => ['[{"date":"2026-03-05","base":"USD","quote":"EGP","rate":0}]', 200],
]);

it('turns a connection that breaks into the same failure', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    expect(fn () => app(UpdateExchangeRates::class)->handle())->toThrow(RateFeedUnavailable::class, 'timed out');
    $this->artisan('currency:fetch-rates')->assertFailed();
});

it('is tried again later, and reported', function () {
    ($this->answer)('{"status":500,"message":"boom"}', 500);
    $job = (new FetchExchangeRates)->withFakeQueueInteractions();

    expect($job->tries)->toBe(count($job->backoff()) + 1)
        ->and(fn () => $job->handle(app(UpdateExchangeRates::class)))->toThrow(RateFeedUnavailable::class, 'boom');
    $job->assertNotReleased();
});

it('waits as long as the feed asks for', function (string $header, int $delay) {
    Exceptions::fake();
    ($this->answer)('{"status":503,"message":"busy"}', 503, ['Retry-After' => $header]);
    $job = (new FetchExchangeRates)->withFakeQueueInteractions();

    $job->handle(app(UpdateExchangeRates::class));

    $job->assertReleased($delay);
    Exceptions::assertReported(RateFeedUnavailable::class);
})->with([
    'seconds' => ['900', 900],
    'a date' => ['Thu, 05 Mar 2026 17:10:00 GMT', 600],
    'too short' => ['1', 60],
    'too long' => ['999999', 21600],
]);

it('is scheduled once a day', function () {
    $events = array_filter(app(Schedule::class)->events(), fn ($event) => $event->description === FetchExchangeRates::class);

    expect($events)->toHaveCount(1)->and(array_first($events)->expression)->toBe('0 17 * * *');
});

it('takes another source by its name', function () {
    $other = new class implements RateFeed
    {
        public function __construct(public readonly string $url = '') {}

        public function name(): string
        {
            return 'other';
        }

        public function rates(string $base, ?string $on = null): array
        {
            return [];
        }

        public function between(string $base, string $from, string $to): array
        {
            return [];
        }
    };
    expect(app(RateFeed::class))->toBeInstanceOf(FrankfurterFeed::class);

    config(['currency.feed' => 'other', 'currency.feeds.other' => ['adapter' => $other::class, 'url' => 'https://rates.example']]);
    expect(app(RateFeed::class)->name())->toBe('other')->and(app(RateFeed::class)->url)->toBe('https://rates.example');

    config(['currency.feed' => 'nobody']);
    expect(fn () => app(RateFeed::class))->toThrow(InvalidArgumentException::class);
});
