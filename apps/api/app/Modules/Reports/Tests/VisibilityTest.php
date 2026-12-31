<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

/** Whatever a member does in private changes no byte of any report or widget of anybody else, the owner included. */
it('answers the others the same before and after somebody records in private', function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    Rates::feed('2026-01-01', ['EGP' => '50', 'EUR' => '0.8']);
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $member = Tenants::member($workspace);
    [$shared, $food, $tag, $contact] = [Accounts::make($workspace, openingBalance: 100000), categoryOf($workspace), tagOf($workspace, 'trip'), contactOf($workspace)];
    $data = ['tag_ids' => [$tag->id], 'contact_id' => $contact->id, 'lines' => [['category_id' => $food->id]]];
    Transactions::expense($workspace, $shared, 700, $data);
    $everybodyElse = everybodyElse($workspace);
    unset($everybodyElse['member']);
    $everybodyElse['another member'] = Tenants::member($workspace);

    $answers = function () use ($workspace, $everybodyElse, $food, $tag, $contact, $shared): array {
        $answers = [];
        foreach ($everybodyElse as $who => $user) {
            foreach ([[], ['from' => '2025-01-01', 'to' => '2026-12-31'], ['filter' => ['category_id' => $food->id]], ['filter' => ['tag_id' => $tag->id]], ['filter' => ['contact_id' => $contact->id]], ['filter' => ['account_id' => $shared->id]]] as $query) {
                foreach (['by-category', 'trend', ...(array_diff_key($query['filter'] ?? [], ['account_id' => 1]) === [] ? ['cash-flow'] : [])] as $report) {
                    $answers["{$who} {$report} ".http_build_query($query)] = reportFor($this, $workspace, $user, $report, $query);
                }
            }
            $answers["{$who} dashboard"] = Tenants::as($this, $user, $workspace)->getJson('/api/v1/dashboard')->assertOk()->json();
        }

        return $answers;
    };
    $before = $answers();

    $secret = Accounts::make($workspace, ['visibility' => 'private', 'opening_on' => '2026-02-01'], 5000000, $member);
    $euros = Accounts::make($workspace, ['visibility' => 'private', 'currency' => 'EUR'], 300, $member);
    $hidden = categoryOf($workspace, 'Lawyer');
    foreach (['2026-01-20', '2026-02-20', '2026-03-10'] as $day) {
        Transactions::expense($workspace, $secret, 123456, [...$data, 'occurred_on' => $day], $member);
        Transactions::income($workspace, $secret, 654321, ['occurred_on' => $day], $member);
        Transactions::expense($workspace, $euros, 777, ['occurred_on' => $day, 'lines' => [['category_id' => $hidden->id]]], $member);
        Transactions::transfer($workspace, $secret, $euros, 5000, ['occurred_on' => $day, 'received' => Money::of(80, 'EUR')], $member);
    }
    expect($answers())->toBe($before)
        ->and(reportFor($this, $workspace, $member, 'by-category')['total']['amount'])->toBeGreaterThan(123456)
        ->and(array_keys(namedEntries(reportFor($this, $workspace, $member, 'by-category')['categories'])))->toBe(['Food', 'Lawyer']);
});
