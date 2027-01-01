<?php

namespace App\Modules\Reports\Files;

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\Tag;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Http\Requests\ReportRequest;
use App\Modules\Reports\Support\CustomQuestion;
use App\Modules\Reports\Support\CustomReport;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\ReportGroups;
use App\Modules\Reports\Support\ResolveFilters;
use Illuminate\Validation\Rule;

/**
 * The report a member put together, and its lent and borrowed.
 *
 * @phpstan-import-type Amounts from CustomReport
 * @phpstan-import-type Entry from CustomReport
 */
final class CustomReportFile implements ReportFile
{
    /** What it can be narrowed down by, and the right to see its name. */
    private const array NAMED = ['account' => 'accounts.view', 'contact' => 'contacts.view', 'tag' => 'categories.view', 'category' => 'categories.view'];

    public function __construct(
        private readonly CustomReport $report,
        private readonly ReportGroups $groups,
        private readonly ResolveFilters $resolve,
        private readonly ExchangeRates $rates,
        private readonly WorkspaceContext $context,
        private readonly Words $words,
    ) {}

    public function rules(ReportRequest $request): array
    {
        return [
            ...$request->periodRules(),
            ...ReportRequest::filterRules(CustomQuestion::FILTERS),
            'show' => ['required', Rule::in(CustomQuestion::SHOWS)],
            'by' => ['required', Rule::in($this->groups->keys())],
        ];
    }

    public function question(array $data): array
    {
        $this->context->authorize('reports.view');
        $question = $this->read($data);
        $this->groups->get($question->by);
        $this->resolve->handle($question->ids, $question->type());
        $named = array_keys(array_filter(self::NAMED, fn (string $permission, string $what): bool => isset($question->ids["{$what}_id"]) && $this->context->can($permission), ARRAY_FILTER_USE_BOTH));
        // The file says what it is about, so it goes with the right to see that.
        if (array_diff($data['named'] ?? [], $named) !== []) {
            throw ApiException::forbidden();
        }

        return [...$question->toArray(), 'named' => $named];
    }

    public function name(array $question): string
    {
        return strtr("{$question['show']}-by-{$question['by']}-{$question['from']}-to-{$question['to']}", '_', '-');
    }

    public function table(array $question, int $most): ReportTable
    {
        $asked = $this->read($question);
        $report = $this->report->of($asked, $most);
        $isFlow = $asked->show === CustomQuestion::FLOW;
        $isByMonth = $asked->by === ReportGroups::MONTH;
        $currency = $this->context->requireWorkspace()->baseCurrency();
        $money = fn (string $key): Column => new Column(__("reports::custom.columns.{$key}").' ('.$this->words->currency($currency).')', Kind::Money);

        return new ReportTable(
            title: (string) __("reports::custom.titles.{$asked->show}", ['group' => mb_strtolower($report['by']['name'])]),
            facts: $this->facts($asked, $question['named']),
            columns: [
                new Column($report['by']['name'], $isByMonth ? Kind::Month : Kind::Text),
                ...($isFlow ? [$money('income'), $money('expense'), $money('left')] : [$money('amount'), new Column((string) __('reports::custom.columns.share'), Kind::Share)]),
            ],
            rows: array_map(fn (array $entry): array => [
                $isByMonth ? $entry['period']['from'] ?? null : $entry['name'],
                ...($isFlow ? self::both($entry) : [$entry['amount'], $entry['share']]),
            ], $report['entries']),
            total: [(string) __('reports::custom.total'), ...($isFlow ? self::both($report['total']) : [$report['total']['amount'], $report['total']['amount']->isZero() ? null : 10000])],
            handedOver: array_map(fn (array $one): array => [$one['name'], $one['amount']], $report['not_counted']),
            note: $report['is_overlapping'] ? (string) __('reports::custom.overlapping') : null,
            bar: $isFlow ? null : 1,
        );
    }

    /**
     * @param  Amounts|Entry  $amounts
     * @return list<Money|null>
     */
    private static function both(array $amounts): array
    {
        return [$amounts['income'], $amounts['expense'], $amounts['amount']];
    }

    /** @param  array<string, mixed>  $data */
    private function read(array $data): CustomQuestion
    {
        return CustomQuestion::from($data, Period::month($this->rates->today()));
    }

    /**
     * The days and what it is narrowed down by, as far as the member may see that.
     *
     * @param  list<string>  $named
     * @return list<array{string, string}>
     */
    private function facts(CustomQuestion $question, array $named): array
    {
        $facts = [
            [(string) __('reports::custom.facts.from'), $this->words->day($question->period->from)],
            [(string) __('reports::custom.facts.to'), $this->words->day($question->period->to)],
        ];
        foreach (['account' => Account::class, 'contact' => Contact::class, 'tag' => Tag::class, 'category' => Category::class] as $what => $model) {
            if (in_array($what, $named, true) && isset($question->ids["{$what}_id"])) {
                $facts[] = [(string) __("reports::custom.facts.{$what}"), $model::query()->findOrFail($question->ids["{$what}_id"])->name];
            }
        }

        return $facts;
    }
}
