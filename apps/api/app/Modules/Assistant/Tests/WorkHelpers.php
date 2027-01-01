<?php

use App\Modules\Ai\Support\AiConsents;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

/** A workspace that works for clients, with one of them. */
function working(object $test): void
{
    chatting($test);
    Features::enable($test->workspace, 'projects', 'time_tracking', 'invoicing');
    $test->client = made($test, 'contacts', ['name' => 'Delta', 'is_client' => true, 'email' => 'pay@delta.example']);
}

/** What the API makes of this, as the owner. */
function made(object $test, string $path, array $body): array
{
    return api($test)->postJson("/api/v1/{$path}", $body)->assertSuccessful()->json('data');
}

function read(object $test, string $path): array
{
    return api($test)->getJson("/api/v1/{$path}")->assertOk()->json('data');
}

function projectFor(object $test, array $data = []): array
{
    return made($test, 'projects', ['contact_id' => $test->client['id'], 'name' => 'Website', 'billing_type' => 'fixed', ...$data]);
}

function egp(int $amount): array
{
    return ['amount' => $amount, 'currency' => 'EGP'];
}

/** @return list<string> the tools Claude is offered for a member with this role, or for the owner */
function toolsFor(object $test, ?string $role = null): array
{
    $user = $role === null ? $test->owner : Tenants::member($test->workspace, $role);
    if ($role !== null) {
        DB::table('ai_consents')->insert(['id' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    }
    $test->claude->says('Hello');
    say($test, 'Hi', $user);

    return array_column(array_last($test->claude->requests)['tools'], 'name');
}

/** What the tool gave Claude. */
function toldClaude(object $test, string $tool, array $input = []): array
{
    $test->claude->calls($tool, $input)->says('Here it is.');
    say($test, 'Show me');

    return $test->claude->toolResult(count($test->claude->requests) - 1);
}
