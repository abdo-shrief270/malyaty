<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Files\Column;
use App\Modules\Reports\Files\Kind;
use App\Modules\Reports\Files\ReportFile;
use App\Modules\Reports\Files\ReportTable;
use App\Modules\Reports\Files\Words;
use App\Modules\Reports\Http\Requests\ReportRequest;

/** Net worth over time as a file: the days of `GET /net-worth/history`. */
final class NetWorthFile implements ReportFile
{
    public function __construct(
        private readonly NetWorth $netWorth,
        private readonly WorkspaceContext $context,
        private readonly ModuleGate $modules,
        private readonly ExchangeRates $rates,
        private readonly Words $words,
    ) {}

    public function rules(ReportRequest $request): array
    {
        return ['months' => ['sometimes', 'nullable', 'bail', 'integer', 'between:1,60']];
    }

    public function question(array $data): array
    {
        if (! $this->modules->enabled('holdings')) {
            throw ApiException::forbidden('module_disabled', details: ['module' => 'holdings']);
        }
        $this->context->authorize('holdings.view');

        $parts = $this->netWorth->parts();
        // The file goes with the right to see any part of it, and with the module of that part.
        if (array_diff($data['parts'] ?? [], $parts) !== []) {
            throw ApiException::forbidden();
        }

        return ['months' => (int) ($data['months'] ?? 12), 'parts' => $parts];
    }

    public function name(array $question): string
    {
        return "net-worth-{$this->rates->today()}";
    }

    public function table(array $question, int $most): ReportTable
    {
        $positions = $this->netWorth->months($question['months']);
        $currency = ' ('.$this->words->currency($this->context->requireWorkspace()->baseCurrency()).')';
        $missing = [...NetWorth::missing($positions), ...array_column(NetWorth::withoutPrice($positions), 'name')];

        return new ReportTable(
            title: (string) __('holdings::reports.net_worth'),
            facts: [],
            columns: [
                new Column((string) __('holdings::reports.day'), Kind::Day),
                new Column(__('holdings::reports.owns').$currency, Kind::Money),
                new Column(__('holdings::reports.owes').$currency, Kind::Money),
                new Column(__('holdings::reports.left').$currency, Kind::Money),
            ],
            rows: array_map(fn (Position $position): array => [$position->day, $position->assets(), $position->liabilities(), $position->net()], $positions),
            note: $missing === [] ? null : (string) __('holdings::reports.missing', ['what' => implode(app()->getLocale() === 'ar' ? '، ' : ', ', $missing)]),
        );
    }
}
