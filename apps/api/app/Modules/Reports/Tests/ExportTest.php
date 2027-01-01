<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Actions\RequestExport;
use App\Modules\Reports\Files\Format;
use App\Modules\Reports\Jobs\BuildExportJob;
use App\Modules\Reports\Models\ReportExport;
use App\Modules\Reports\Support\ReportGroup;
use App\Modules\Reports\Support\ReportGroups;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Storage::fake('local');
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'name' => 'My money']);
    $this->owner = $this->workspace->owner;
    $this->cash = Accounts::make($this->workspace, ['name' => 'Cash']);
    foreach ([['Rent', 10800000], ['Eating "out", daily', 2190050], ['=HYPERLINK("http://x","y")', 5], ['مطاعم', 300]] as [$name, $amount]) {
        Transactions::expense($this->workspace, $this->cash, $amount, ['occurred_on' => '2026-02-01', 'lines' => [['category_id' => categoryOf($this->workspace, $name)->id]]]);
    }
    Transactions::expense($this->workspace, $this->cash, 500000, ['occurred_on' => '2026-02-01', 'lines' => [['category_id' => handedOver($this->workspace)->id]]]);
    $this->year = ['show' => 'spending', 'by' => 'category', 'from' => '2026-01-01', 'to' => '2026-12-31'];
    $this->as = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->ask = fn (string $format = 'csv', array $more = [], $user = null) => ($this->as)($user)->postJson('/api/v1/reports/export', ['report' => 'custom', 'format' => $format, ...$this->year, ...$more]);
    $this->files = fn (): array => Storage::disk('local')->allFiles();
});

it('makes a CSV that opens in Excel and runs nothing', function () {
    $file = reportFileFor($this, $this->workspace, $this->owner, [...$this->year, 'format' => 'csv']);
    expect($file)->toBe("\u{FEFF}".<<<'CSV'
        Category,"Amount (EGP)","Share (%)"
        Rent,108000.00,83.14
        "Eating ""out"", daily",21900.50,16.86
        مطاعم,3.00,0.00
        "'=HYPERLINK(""http://x"",""y"")",0.05,0.00
        Total,129903.55,100.00

        "Lent and borrowed","Not counted in the numbers above"
        Taxes,5000.00

        CSV);
    expect(reportFileFor($this, $this->workspace, $this->owner, [...$this->year, 'show' => 'flow', 'by' => 'month', 'to' => '2026-02-28', 'format' => 'csv']))
        ->toStartWith("\u{FEFF}Month,\"Money in (EGP)\",\"Money out (EGP)\",\"Left (EGP)\"\n2026-01,0.00,0.00,0.00\n2026-02,0.00,129903.55,-129903.55\nTotal,0.00,129903.55,-129903.55\n");
    // Whatever a name starts with.
    foreach (['+1', '-2+3', '@x', "\t=1", '＝1', ' =1'] as $name) {
        Tenants::within($this->workspace, fn () => DB::table('accounts')->where('id', $this->cash->id)->update(['name' => $name]));
        expect(reportFileFor($this, $this->workspace, $this->owner, [...$this->year, 'by' => 'account', 'format' => 'csv']))->toContain("'{$name}");
    }
});

it('makes a workbook with real numbers and days', function () {
    [$rows, $xml] = reportSheet(reportFileFor($this, $this->workspace, $this->owner, [...$this->year, 'format' => 'xlsx']));
    expect($rows[1]['A'][0])->toBe('Spending by category')->and($rows[2]['B'][0])->toBe('January 1, 2026')
        ->and(array_column($rows[5], 0))->toBe(['Category', 'Amount (EGP)', 'Share'])
        ->and(array_column($rows[6], 0))->toBe(['Rent', '108000.00', '0.8314'])
        ->and(array_column($rows[10], 0))->toBe(['Total', '129903.55', '1.0000'])
        // It is text, and stays text when somebody edits it.
        ->and($rows[9]['A'])->toBe(['=HYPERLINK("http://x","y")', 11])
        ->and($xml)->not->toContain('<f>')->not->toContain('rightToLeft')
        ->and(array_column($rows[14], 0))->toBe(['Taxes', '5000.00']);

    [$rows, $xml] = reportSheet(reportFileFor($this, $this->workspace, $this->owner, [...$this->year, 'by' => 'month', 'format' => 'xlsx'], 'ar'));
    expect($xml)->toContain('rightToLeft="1"')->and($rows[1]['A'][0])->toBe('المصروفات حسب الشهر')->and($rows[5]['B'][0])->toBe('المبلغ (ج.م)')
        // 2026-02-01 as a spreadsheet counts days.
        ->and($rows[7]['A'])->toBe(['46054', 8]);
});

it('makes a PDF in both languages, also of the worst that can be typed', function (string $language) {
    $pdf = reportFileFor($this, $this->workspace, $this->owner, [...$this->year, 'format' => 'pdf'], $language);
    expect($pdf)->toStartWith('%PDF-')->toContain('Cairo');
    Tenants::within($this->workspace, fn () => DB::table('categories')->where('name', 'Rent')->update(['name' => mb_substr(str_repeat('#panic("x")*_$<>', 9), 0, 100)]));
    foreach (['category', 'month'] as $by) {
        foreach (['flow', 'income'] as $show) {
            expect(reportFileFor($this, $this->workspace, $this->owner, [...$this->year, 'show' => $show, 'by' => $by, 'format' => 'pdf'], $language))->toStartWith('%PDF-');
        }
    }
})->with(['ar', 'en']);

it('gives the file to whoever asked and nobody else', function () {
    $answer = ($this->ask)()->assertStatus(202)->assertContract()->json('data');
    expect($answer)->toMatchArray(['report' => 'custom', 'format' => 'csv', 'status' => 'queued', 'file_name' => 'spending-by-category-2026-01-01-to-2026-12-31.csv', 'size' => null, 'expires_at' => null]);
    ($this->as)()->getJson("/api/v1/exports/{$answer['id']}")->assertOk()->assertContract()->assertJsonPath('data.expires_at', '2026-03-16T10:00:00Z')->assertJsonMissingPath('data.path');
    $download = ($this->as)()->get("/api/v1/exports/{$answer['id']}/download")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($download->headers->get('Content-Disposition'))->toBe('attachment; filename=spending-by-category-2026-01-01-to-2026-12-31.csv');

    foreach ([Tenants::member($this->workspace), Tenants::member($this->workspace, Role::ADMIN)] as $user) {
        ($this->as)($user)->getJson("/api/v1/exports/{$answer['id']}")->assertApiError(404, 'not_found')->assertContract();
        ($this->as)($user)->getJson("/api/v1/exports/{$answer['id']}/download")->assertApiError(404, 'not_found');
    }
    // Their own file, out of another workspace of theirs.
    $other = Tenants::workspace($this->owner);
    Tenants::as($this, $this->owner, $other)->getJson("/api/v1/exports/{$answer['id']}")->assertApiError(404, 'not_found');
    Tenants::as($this, $this->owner, $other)->getJson("/api/v1/exports/{$answer['id']}/download")->assertApiError(404, 'not_found');

    // A viewer may look, so they may save what they look at.
    expect(reportFileFor($this, $this->workspace, Tenants::member($this->workspace, Role::VIEWER), [...$this->year, 'format' => 'csv']))->toContain('Rent,108000.00');
});

it('refuses what the report itself refuses', function () {
    ($this->as)()->postJson('/api/v1/reports/export', [])->assertValidationFailed(['report', 'format'])->assertContract();
    ($this->ask)('doc', ['show' => 'x'])->assertValidationFailed(['format', 'show']);
    ($this->ask)('csv', ['from' => '2020-01-01'])->assertValidationFailed(['to']);
    ($this->ask)('csv', ['filter' => ['account_id' => Accounts::make(Tenants::workspace())->id]])->assertValidationFailed(['filter.account_id']);
    $reader = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Reader', ['reports.view']));
    ($this->ask)('csv', ['by' => 'account'], $reader)->assertApiError(403, 'forbidden')->assertContract();
    ($this->ask)('csv', [], Tenants::member($this->workspace, Tenants::role($this->workspace, 'Blind', ['accounts.view'])))->assertApiError(403, 'forbidden');
    expect(Tenants::within($this->workspace, fn () => ReportExport::query()->count()))->toBe(0);
});

it('makes one file when it is asked for twice, and writes down little', function () {
    Queue::fake();
    $first = ($this->ask)()->assertStatus(202)->json('data.id');
    expect(($this->ask)()->assertStatus(202)->json('data.id'))->toBe($first);
    Queue::assertPushed(BuildExportJob::class, 1);
    expect(($this->ask)('xlsx')->json('data.id'))->not->toBe($first)->and(($this->ask)('csv', ['by' => 'month'])->json('data.id'))->not->toBe($first);
    ($this->as)()->getJson("/api/v1/exports/{$first}/download")->assertApiError(409, 'export_not_ready')->assertContract();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'report.exported')->where('subject_id', $first)->sole());
    expect($log->changes)->toEqual(['report' => 'custom', 'format' => 'csv'])->and($log->user_id)->toBe($this->owner->id);

    // Nothing came of it in five minutes: it has failed, and the next one is new.
    $this->travel(6)->minutes();
    ($this->as)()->getJson("/api/v1/exports/{$first}")->assertJsonPath('data.status', 'failed');
    expect(($this->ask)()->json('data.id'))->not->toBe($first);
});

it('leaves nothing behind when the transaction around it is rolled back', function () {
    Queue::fake();
    Tenants::within($this->workspace, function () {
        $count = ActivityLog::query()->count();
        DB::beginTransaction();
        app(RequestExport::class)->handle('custom', $this->year, Format::Csv);
        expect(ReportExport::query()->count())->toBe(1);
        DB::rollBack();
        expect(ReportExport::query()->count())->toBe(0)->and(ActivityLog::query()->count())->toBe($count);
    }, as: $this->owner);
    Queue::assertNothingPushed();
});

it('stops at so many files for a member and for a workspace', function () {
    config(['reports.exports.per_hour' => 2, 'reports.exports.per_day' => 3]);
    Queue::fake();
    $member = Tenants::member($this->workspace);
    ($this->ask)()->assertStatus(202);
    $this->travel(10)->minutes();
    ($this->ask)()->assertStatus(202);
    $wait = ($this->ask)('pdf')->assertApiError(429, 'rate_limited')->assertContract();
    expect((int) $wait->headers->get('Retry-After'))->toBe(3000);
    ($this->ask)('csv', [], $member)->assertStatus(202);
    // The workspace has had its three.
    ($this->ask)('pdf', [], $member)->assertApiError(429, 'rate_limited');
    $this->travel(61)->minutes();
    ($this->ask)('pdf')->assertApiError(429, 'rate_limited');
    $this->travel(23)->hours();
    ($this->ask)('pdf')->assertStatus(202);
    Tenants::as($this, $this->owner, $other = Tenants::workspace($this->owner))->postJson('/api/v1/reports/export', ['report' => 'custom', 'format' => 'csv', ...$this->year])->assertStatus(202);
    expect(Tenants::within($other, fn () => ReportExport::query()->count()))->toBe(1);
});

it('makes it with the rights there are when it is made', function () {
    $member = Tenants::member($this->workspace);
    // The job binds the workspace itself when a worker runs it.
    $within = fn (Closure $work) => Tenants::within($this->workspace, $work);
    $role = fn (Role $role) => $within(fn () => WorkspaceMember::query()->where('user_id', $member->id)->update(['role_id' => $role->id]));
    $make = function (Closure $meanwhile, array $more = []) use ($member, $within): array {
        Queue::fake();
        $id = ($this->ask)('csv', $more, $member)->assertStatus(202)->json('data.id');
        $meanwhile();
        $within(fn () => app()->call([Queue::pushed(BuildExportJob::class)->last(), 'handle']));

        return $within(fn () => ReportExport::query()->findOrFail($id)->only(['status', 'path']));
    };

    $reader = Tenants::role($this->workspace, 'Reader', ['reports.view']);
    expect($make(fn () => $role($reader), ['by' => 'account']))->toBe(['status' => 'failed', 'path' => null]);
    $role(Role::system(Role::MEMBER));
    $tag = tagOf($this->workspace, 'trip');
    expect($make(fn () => $within(fn () => DB::table('tags')->delete()), ['filter' => ['tag_id' => $tag->id]])['status'])->toBe('failed');

    // What they see by then is in it, and what they see no more is not.
    $done = $make(fn () => $within(fn () => DB::table('accounts')->where('id', $this->cash->id)->update(['visibility' => 'private', 'owner_user_id' => $this->owner->id])
        && DB::table('transactions')->where('account_id', $this->cash->id)->update(['visibility' => 'private', 'owner_user_id' => $this->owner->id])));
    expect($done['status'])->toBe('ready')->and(Storage::disk('local')->get($done['path']))->toContain('Total,0.00')->not->toContain('Rent');

    expect($make(fn () => $within(fn () => WorkspaceMember::query()->where('user_id', $member->id)->delete()))['status'])->toBe('failed');
});

it('does not give it away when the right, the module or the thing is gone', function () {
    $member = Tenants::member($this->workspace);
    $tag = tagOf($this->workspace, 'trip');
    $id = ($this->ask)('csv', ['by' => 'account'], $member)->json('data.id');
    $tagged = ($this->ask)('csv', ['filter' => ['tag_id' => $tag->id]], $member)->json('data.id');
    $download = fn (string $id) => ($this->as)($member)->getJson("/api/v1/exports/{$id}/download");
    $download($id)->assertOk();
    $download($tagged)->assertOk();
    Tenants::within($this->workspace, fn () => DB::table('tags')->delete());
    $download($tagged)->assertApiError(403, 'forbidden')->assertContract();

    $role = fn (Role $role) => Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->update(['role_id' => $role->id]));
    $role(Tenants::role($this->workspace, 'Reader', ['reports.view']));
    $download($id)->assertApiError(403, 'forbidden');
    $role(Tenants::role($this->workspace, 'Blind', ['accounts.view']));
    ($this->as)($member)->getJson("/api/v1/exports/{$id}")->assertApiError(403, 'forbidden');
    Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->delete());
    $download($id)->assertApiError(403, 'workspace_forbidden');
});

it('says so when the file could not be made', function () {
    config(['kernel.pdf.typst' => '/bin/false']);
    Queue::fake();
    $id = ($this->ask)('pdf')->json('data.id');
    $job = Queue::pushed(BuildExportJob::class)->sole();
    expect(fn () => Tenants::within($this->workspace, fn () => app()->call([$job, 'handle'])))->toThrow(RuntimeException::class);
    // The worker tries it once more before it gives up.
    ($this->as)()->getJson("/api/v1/exports/{$id}")->assertJsonPath('data.status', 'queued');
    app(WorkspaceContext::class)->forget();
    $job->failed(new RuntimeException);
    ($this->as)()->getJson("/api/v1/exports/{$id}")->assertJsonPath('data.status', 'failed')->assertContract();
    ($this->as)()->getJson("/api/v1/exports/{$id}/download")->assertApiError(409, 'export_not_ready');
    expect(($this->files)())->toBe([]);

    // A job that runs again after it was given up, or whose row is gone, makes nothing.
    Tenants::within($this->workspace, fn () => app()->call([$job, 'handle']));
    Tenants::within($this->workspace, fn () => ReportExport::query()->delete());
    Tenants::within($this->workspace, fn () => app()->call([$job, 'handle']));
    $job->failed(null);
    expect(($this->files)())->toBe([]);
});

it('keeps no file of an account that was deleted meanwhile', function () {
    Queue::fake();
    // While the numbers are read.
    app(ReportGroups::class)->register(new ReportGroup('test_gone', 'reports::custom.groups.tag', 'reports::custom.none.tag', 'transactions.account_id', function (): array {
        ReportExport::query()->delete();

        return [];
    }));
    ($this->ask)('csv', ['by' => 'test_gone'])->assertStatus(202);
    Tenants::within($this->workspace, fn () => app()->call([Queue::pushed(BuildExportJob::class)->sole(), 'handle']));
    expect(($this->files)())->toBe([]);
});

it('deletes the files after a day', function () {
    $id = ($this->ask)()->json('data.id');
    expect(($this->files)())->toHaveCount(1)->and(($this->files)()[0])->toStartWith("attachments/{$this->workspace->id}/reports/");
    Queue::fake();
    $lost = ($this->ask)('xlsx')->json('data.id');
    $this->travel(23)->hours();
    $this->artisan('reports:prune-exports')->assertSuccessful();
    ($this->as)()->getJson("/api/v1/exports/{$id}/download")->assertOk();

    $this->travel(61)->minutes();
    ($this->as)()->getJson("/api/v1/exports/{$id}")->assertApiError(404, 'not_found');
    ($this->as)()->getJson("/api/v1/exports/{$id}/download")->assertApiError(404, 'not_found');
    $new = ($this->ask)('pdf')->json('data.id');
    $this->artisan('reports:prune-exports')->expectsOutputToContain('2 file(s)')->assertSuccessful();
    expect(($this->files)())->toBe([])->and(Tenants::within($this->workspace, fn () => ReportExport::query()->pluck('id')->all()))->toBe([$new]);
});

it('saves net worth over time as a file', function () {
    $question = ['report' => 'net_worth', 'months' => 2, 'format' => 'csv'];
    Features::disable($this->workspace, 'holdings');
    ($this->as)()->postJson('/api/v1/reports/export', $question)->assertApiError(403, 'module_disabled')->assertContract();
    Features::enable($this->workspace, 'holdings');
    ($this->as)()->postJson('/api/v1/reports/export', [...$question, 'months' => 61])->assertValidationFailed(['months']);
    ($this->as)(Tenants::member($this->workspace, Tenants::role($this->workspace, 'Reader', ['reports.view'])))->postJson('/api/v1/reports/export', $question)->assertApiError(403, 'forbidden');

    Accounts::make($this->workspace, ['name' => 'Bank', 'opening_on' => '2026-01-01'], 20000000);
    $points = ($this->as)()->getJson('/api/v1/net-worth/history?months=2')->assertOk()->json('data');
    $plain = fn (array $money): string => sprintf('%d.%02d', intdiv($money['amount'], 100), abs($money['amount'] % 100));
    $lines = explode("\n", trim(reportFileFor($this, $this->workspace, $this->owner, $question)));
    expect($lines[0])->toBe("\u{FEFF}Day,\"You own (EGP)\",\"You owe (EGP)\",\"Left (EGP)\"")
        ->and(array_slice($lines, 1))->toBe(array_map(fn (array $point): string => implode(',', [$point['on'], $plain($point['assets']), $plain($point['liabilities']), $plain($point['net'])]), $points))
        ->and(count($points))->toBe(3);
    expect(reportFileFor($this, $this->workspace, $this->owner, [...$question, 'format' => 'pdf'], 'ar'))->toStartWith('%PDF-')
        ->and(reportSheet(reportFileFor($this, $this->workspace, $this->owner, [...$question, 'format' => 'xlsx']))[0][4]['A'][1])->toBe(9);
});
