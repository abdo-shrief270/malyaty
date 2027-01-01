<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/** The zakat of the user, which nobody else sees. Nothing else shows Claude anything of it: it is about their faith, so they have to ask. */
final class ShowZakat extends ReadTool
{
    public function name(): string
    {
        return 'show_zakat';
    }

    public function description(): string
    {
        return 'The zakat of the user themselves, as the app estimates it. Only when they ask about it. `now` is what it would be today: what counts, what they owe is taken off, the least amount (`nisab`), the day it is due, and in `calculation` what is kept for this year with what is paid and left. `settings` is how it is worked out and each thing that can count, with its id. `years` are those kept until now.';
    }

    protected function module(): string
    {
        return 'zakat';
    }

    protected function permissions(): array
    {
        return ['zakat.view'];
    }

    protected function fields(): array
    {
        return ['what' => self::choice(['now', 'settings', 'years'], '`now` when left out.')];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        return match ($input->text('what') ?? 'now') {
            'now' => self::now($api->get('zakat')['data']),
            'settings' => $api->get('zakat/profile')['data'],
            'years' => ['years' => array_map(self::year(...), $api->get('zakat/calculations', ['limit' => 20])['data'])],
            default => throw Refusal::input('`what` is not one of these.'),
        };
    }

    /**
     * @param  array<string, mixed>  $zakat
     * @return array<string, mixed>
     */
    private static function now(array $zakat): array
    {
        foreach (['counted', 'deducted'] as $part) {
            $zakat[$part] = array_map(fn (array $group): array => [...$group, 'items' => array_map(fn (array $item): array => array_diff_key($item, ['id' => true]), $group['items'])], $zakat[$part]);
        }

        return [...$zakat, 'due_on_hijri' => $zakat['due_on_hijri']['text'] ?? null, 'calculation' => $zakat['calculation'] === null ? null : self::year($zakat['calculation'])];
    }

    /**
     * @param  array<string, mixed>  $year
     * @return array<string, mixed> without what it was made of then
     */
    private static function year(array $year): array
    {
        return [...array_diff_key($year, ['counted' => true, 'deducted' => true]), 'due_on_hijri' => $year['due_on_hijri']['text']];
    }
}
