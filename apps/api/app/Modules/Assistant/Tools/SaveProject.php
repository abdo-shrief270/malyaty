<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/**
 * Its stages have a tool of their own (SaveStages): they take the turn of the dues, and this one may hold the workspace's
 * row already. Whoever has the turn and writes something waits for that row, so the two would wait for each other.
 */
final class SaveProject extends WriteTool
{
    private const array AMOUNTS = ['contract_amount' => 'price', 'hourly_rate' => 'hourly_rate', 'budget' => 'budget'];

    public function name(): string
    {
        return 'save_project';
    }

    public function description(): string
    {
        return 'Prepares a project, which is work for a client, or a change of one when `project_id` is passed. A new one needs client, name and `billing_type`. Its stages are added with `save_stages` once it is saved.';
    }

    protected function module(): string
    {
        return 'projects';
    }

    protected function permissions(): array
    {
        return ['projects.create', 'projects.update'];
    }

    protected function fields(): array
    {
        return [
            'project_id' => self::text('The one to change, from `list_projects`. Leave it out for a new one.'),
            'contact_id' => self::text('The client, from `list_contacts`. Prepare a new contact first when they are not there, and wait until it is saved.'),
            'name' => self::text('A short name for the work.'),
            'billing_type' => self::choice(['fixed', 'hourly'], '`fixed` for one price, `hourly` when the client pays by the hour.'),
            'contract_amount' => self::amount('The whole price. Only for a fixed one, and not an income yet.'),
            'hourly_rate' => self::amount('The price of an hour. An hourly one needs it.'),
            'budget' => self::amount('What the user plans to spend on it.'),
            'currency' => self::text('ISO 4217 code. The base currency when left out.'),
            'status' => self::choice(['lead', 'active', 'paused', 'done', 'cancelled'], '`lead` has not started. `active` when left out.'),
            'starts_on' => self::day('The first day.'),
            'ends_on' => self::day('The day it should be done.'),
            'notes' => self::text('Empty to remove them.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('project_id');
        if ($input->optionalId('contact_id') !== null) {
            self::holdContact($input->id('contact_id'));
        }
        // A change of nothing answers with what is there and keeps others from billing it. They hold the project and then write, so
        // it comes before the workspace.
        $held = $id === null ? null : $api->ask('PATCH', "projects/{$id}");
        $before = $held['data'] ?? null;
        if (($input->text('billing_type') ?? $before['billing_type'] ?? null) === 'hourly') {
            // The first one by the hour switches time tracking on.
            self::holdWorkspace();
        }
        $fields = $input->only('contact_id', 'name', 'billing_type', 'currency', 'status', 'starts_on', 'ends_on', 'notes');
        $amounts = $input->only(...array_keys(self::AMOUNTS));
        if ($amounts !== []) {
            $currency = $input->text('currency') ?? $before['currency'] ?? $api->get('me/capabilities')['workspace']['base_currency'];
            foreach ($amounts as $field => $amount) {
                $fields[$field] = $amount === null ? null : $input->money($field, $currency);
            }
        }
        $answer = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'projects' : "projects/{$id}", $fields);
        $after = $answer['data'];

        $card = Card::of($id === null ? 'new_project' : 'change_project', $id === null ? 'briefcase' : 'pencil')->for($after['name'])->amount($after['contract_amount'])->links('project', $after['id'])
            ->change('name', $before['name'] ?? null, $after['name'])
            ->change('contact', $before['contact']['name'] ?? null, $after['contact']['name'])
            ->change('billing', $before['billing_type'] ?? null, $after['billing_type'], 'choice');
        if ($before !== null) {
            $card->change('currency', $before['currency'], $after['currency']);
        }
        foreach (self::AMOUNTS as $field => $label) {
            $card->change($label, $before[$field] ?? null, $after[$field], 'money');
        }
        $card->change('begins_on', $before['starts_on'] ?? null, $after['starts_on'], 'date')
            ->change('ends_on', $before['ends_on'] ?? null, $after['ends_on'], 'date')
            ->change('project_status', $before['status'] ?? null, $after['status'], 'choice')
            ->change('notes', $before['notes'] ?? null, $after['notes']);
        // Another currency writes the amounts of its stages anew.
        $stages = array_column($before['milestones'] ?? [], null, 'id');
        foreach ($after['milestones'] as $stage) {
            $was = $stages[$stage['id']]['amount'] ?? $stage['amount'];
            if ($was !== $stage['amount']) {
                $card->row('stage', $stage['title'])->row('price', $stage['amount'], 'money', $was);
            }
        }
        foreach ([...$held['meta']['modules_enabled'] ?? [], ...$answer['meta']['modules_enabled']] as $feature) {
            $card->row('also_on', $feature, 'feature');
        }

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
