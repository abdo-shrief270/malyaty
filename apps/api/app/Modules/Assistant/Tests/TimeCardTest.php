<?php

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
    working($this);
    $this->project = projectFor($this, ['name' => 'Advice', 'billing_type' => 'hourly', 'hourly_rate' => egp(50000)]);
});

it('prepares time, saves nothing, and saves it on the tap', function () {
    $action = proposed($this, 'save_time', ['project_id' => $this->project['id'], 'minutes' => 210, 'note' => 'Call']);
    expect($action['card'])->toMatchArray(['title' => 'Time worked', 'icon' => 'clock', 'summary' => 'Advice', 'amount' => null])
        ->and(rows($action['card']))->toBe(['Project' => 'Advice', 'Time' => '3 h 30 min', 'Date' => '2026-12-31', 'What' => 'Call', 'The client pays for it' => 'Yes'])
        ->and(array_column($action['card']['rows'], 'type'))->toBe(['text', 'text', 'date', 'text', 'text'])
        ->and(read($this, 'time-entries'))->toBe([]);

    // Tapped after midnight it is still the time of that day.
    $this->travel(1)->days();
    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('time_entry')->and(read($this, "time-entries/{$link['id']}"))->toMatchArray(['minutes' => 210, 'worked_on' => '2026-12-31', 'billable' => true]);

    $change = proposed($this, 'save_time', ['time_entry_id' => $link['id'], 'minutes' => 45, 'note' => '', 'is_billable' => false]);
    expect(rows($change['card']))->toBe(['Time' => ['3 h 30 min', '45 min'], 'What' => ['Call', null], 'The client pays for it' => ['Yes', 'No']]);
    confirm($this, $change['id'])->assertOk();
    // It kept its day.
    expect(read($this, "time-entries/{$link['id']}"))->toMatchArray(['minutes' => 45, 'worked_on' => '2026-12-31', 'note' => null, 'billable' => false]);

    $delete = proposed($this, 'delete_record', ['type' => 'time_entry', 'id' => $link['id']]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this time?', 'is_danger' => true])->and(rows($delete['card']))->toBe(['Project' => 'Advice', 'Time' => '45 min', 'Date' => '2026-12-31'])
        ->and(read($this, 'time-entries'))->toHaveCount(1);
    confirm($this, $delete['id'])->assertOk();
    expect(read($this, 'time-entries'))->toBe([]);
});

it('tells Claude how much was worked and what of it is not invoiced', function () {
    made($this, 'time-entries', ['project_id' => $this->project['id'], 'minutes' => 90]);
    made($this, 'time-entries', ['project_id' => $this->project['id'], 'minutes' => 30, 'worked_on' => '2026-11-30', 'billable' => false]);

    $december = toldClaude($this, 'list_time', ['project_id' => $this->project['id'], 'from' => '2026-12-01', 'to' => '2026-12-31', 'only_mine' => true, 'is_invoiced' => false]);
    expect($december['data'])->toHaveCount(1)->and($december['meta']['totals'])->toMatchArray(['minutes' => 90, 'not_invoiced_minutes' => 90, 'not_invoiced_worth' => '750.00 EGP'])
        ->and(toldClaude($this, 'list_time', ['is_billable' => false])['data'][0])->toMatchArray(['minutes' => 30, 'worked_on' => '2026-11-30'])
        ->and(toldClaude($this, 'list_time')['meta']['totals']['minutes'])->toBe(120);
});
