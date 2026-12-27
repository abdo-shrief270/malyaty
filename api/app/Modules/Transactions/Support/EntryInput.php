<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Currency\Rules\TypedRate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The fields of an income or expense, and those of a transfer, as clients send them: checked for their shape and turned
 * into what the Actions take. One place for POST, PATCH, templates and the use of a template. Whether the fields fit
 * together and name things that exist is for EntryAssembler, under a lock.
 */
final class EntryInput
{
    private const string NEW = 'new';

    private const string CHANGE = 'change';

    private const string TEMPLATE = 'template';

    /** One line of text without control characters. */
    public const string LINE = 'regex:/\A\P{Cc}+\z/u';

    private const array ENTRY_ONLY = ['account_id', 'lines'];

    private const array TRANSFER_ONLY = ['from_account_id', 'to_account_id', 'received'];

    /** The API answers with these. They are the app's to set. */
    private const array NOT_THEIRS = ['direction', 'source', 'source_ref', 'base_amount', 'fx_rate', 'owner_user_id', 'created_by', 'transfer_group_id'];

    /**
     * @param  array<string, mixed>  $input
     * @return array{type: string, account_id: string, amount: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, lines?: list<array{category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>, fx_typed?: array{rate: string, per: string}|null, visibility?: string, tag_ids?: list<string>, status?: string}
     *
     * @throws ValidationException
     */
    public static function newEntry(array $input): array
    {
        /** @var array{type: string, account_id: string, amount: Money} $data */
        $data = self::toData(self::validate($input, self::entry(self::NEW)));

        return $data;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{from_account_id: string, to_account_id: string, amount: Money, received?: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, fx_typed?: array{rate: string, per: string}|null, visibility?: string, tag_ids?: list<string>, status?: string}
     *
     * @throws ValidationException
     */
    public static function newTransfer(array $input): array
    {
        /** @var array{from_account_id: string, to_account_id: string, amount: Money} $data */
        $data = self::toData(self::validate($input, self::transfer(self::NEW)));

        return $data;
    }

    /**
     * What a PATCH of this transaction says, and nothing it leaves out.
     *
     * @param  array<string, mixed>  $input
     * @return array{type?: string, account_id?: string, from_account_id?: string, to_account_id?: string, amount?: Money, received?: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, lines?: list<array{id?: string, category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>, fx_typed?: array{rate: string, per: string}|null, visibility?: string, tag_ids?: list<string>}
     *
     * @throws ValidationException
     */
    public static function change(Transaction $transaction, array $input): array
    {
        return self::toData(self::validate($input, $transaction->isTransfer() ? self::transfer(self::CHANGE) : self::entry(self::CHANGE)));
    }

    /**
     * The rules for the payload of a template, for the request that has one in `payload`.
     *
     * @return array<string, mixed>
     */
    public static function templateRules(mixed $type): array
    {
        return self::prefixed([
            ...($type === Transaction::TRANSFER ? self::transfer(self::TEMPLATE) : self::entry(self::TEMPLATE)),
            'type' => ['required', 'bail', 'string', Rule::in(Transaction::TYPES)],
        ]);
    }

    /**
     * The payload as it is stored: only fields we know, each written in one way.
     *
     * @param  array<string, mixed>  $payload  what passed templateRules()
     * @param  array<string, mixed>  $input  the payload as it was sent
     * @return array<string, mixed>
     *
     * @throws ApiException `422 validation_failed`
     */
    public static function templatePayload(array $payload, array $input): array
    {
        $payload = json_decode((string) json_encode(self::toData(self::withAllLines($payload, $input))), true);
        if (isset($payload['lines'])) {
            // "No category" is what a line has that does not name one.
            $lines = array_map(fn (array $line) => Arr::whereNotNull($line), $payload['lines']);
            if (count($lines) === 1) {
                // It follows from the amount. Left in, it would be wrong as soon as somebody uses the template with another one.
                unset($lines[0]['amount']);
            }
            $empty = array_keys($lines, [], true);
            if (count($lines) > 1 && $empty !== []) {
                // A part of the amount, and nobody could say which.
                throw Refused::fields(array_fill_keys(array_map(fn (int $index) => "payload.lines.{$index}", $empty), 'template_line_empty'));
            }
            $payload['lines'] = $lines;
            if ($empty !== []) {
                // One line that says nothing is what a transaction has without any.
                unset($payload['lines']);
            }
        }
        // The same for what arrives.
        if (isset($payload['received'], $payload['amount']) && $payload['received'] === $payload['amount']) {
            unset($payload['received']);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(string $mode): array
    {
        $needed = $mode === self::NEW ? 'required' : 'filled';

        return [
            ...self::common($mode),
            ...array_fill_keys(self::TRANSFER_ONLY, ['missing']),
            'type' => [$needed, 'bail', 'string', Rule::in([Transaction::INCOME, Transaction::EXPENSE])],
            'account_id' => [$needed, 'bail', 'string', 'ulid'],
            'lines' => ['filled', 'bail', 'array', 'list', 'max:'.Transaction::MAX_LINES],
            'lines.*' => ['array'],
            // Only a line that is there has an id.
            'lines.*.id' => $mode === self::CHANGE ? ['filled', 'bail', 'string', 'ulid'] : ['missing'],
            'lines.*.category_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'lines.*.amount' => ['filled', 'bail', new MoneyRule(allowZero: false)],
            'lines.*.amount.currency' => ['bail', 'string', new KnownCurrency],
            'lines.*.note' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.TransactionLine::MAX_NOTE, self::LINE],
            ...Arr::mapWithKeys(TransactionLine::DIMENSIONS, fn (string $column) => ["lines.*.{$column}" => ['sometimes', 'nullable', 'bail', 'string', 'ulid']]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function transfer(string $mode): array
    {
        $needed = $mode === self::NEW ? 'required' : 'filled';

        return [
            ...self::common($mode),
            ...array_fill_keys(self::ENTRY_ONLY, ['missing']),
            'type' => ['filled', Rule::in([Transaction::TRANSFER])],
            'from_account_id' => [$needed, 'bail', 'string', 'ulid'],
            'to_account_id' => [$needed, 'bail', 'string', 'ulid'],
            'received' => ['filled', 'bail', new MoneyRule(allowZero: false)],
            'received.currency' => ['bail', 'string', new KnownCurrency],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function common(string $mode): array
    {
        $isTemplate = $mode === self::TEMPLATE;

        return [
            ...array_fill_keys(self::NOT_THEIRS, ['missing']),
            'amount' => [$mode === self::NEW ? 'required' : 'filled', 'bail', new MoneyRule(allowZero: false)],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            // The bounds keep out years nobody means and PostgreSQL has no date for.
            'occurred_on' => $isTemplate ? ['missing'] : ['filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
            'description' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.Transaction::MAX_DESCRIPTION, self::LINE],
            'contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'branch_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'tag_ids' => ['sometimes', 'bail', 'array', 'list', 'max:'.Transaction::MAX_TAGS],
            'tag_ids.*' => ['bail', 'string', 'ulid'],
            'fx_typed' => $isTemplate ? ['missing'] : ['sometimes', 'nullable', 'bail', 'array:rate,per', 'required_array_keys:rate,per'],
            ...($isTemplate ? [] : [
                'fx_typed.rate' => ['filled', 'bail', 'string', new TypedRate],
                'fx_typed.per' => ['filled', 'bail', 'string', new KnownCurrency],
            ]),
            'visibility' => $isTemplate ? ['missing'] : ['filled', Rule::in([Transaction::VISIBILITY_WORKSPACE, Transaction::VISIBILITY_PRIVATE])],
            // A transaction changes its status at /submit, /post and /void.
            'status' => $mode === self::NEW ? ['filled', Rule::in([Transaction::DRAFT, Transaction::PENDING, Transaction::POSTED])] : ['missing'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function validate(array $input, array $rules): array
    {
        return self::withAllLines(Validator::make($input, $rules)->validate(), $input);
    }

    /**
     * The validator leaves out a line that says nothing, and puts the others in another order. A line is a line all the
     * same, and may be one too many.
     *
     * @param  array<string, mixed>  $data  what the validator gave back
     * @param  array<string, mixed>  $input  what it was given
     * @return array<string, mixed>
     */
    private static function withAllLines(array $data, array $input): array
    {
        if (is_array($input['lines'] ?? null) && $input['lines'] !== []) {
            $data['lines'] = array_map(fn (int $index) => $data['lines'][$index] ?? [], array_keys($input['lines']));
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data  what passed the rules
     * @return array<string, mixed>
     */
    private static function toData(array $data): array
    {
        $data = self::withLowerIds($data);
        foreach (['amount', 'received'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Money::fromArray($data[$field]);
            }
        }
        foreach ($data['lines'] ?? [] as $index => $line) {
            if (isset($line['amount'])) {
                $data['lines'][$index]['amount'] = Money::fromArray($line['amount']);
            }
        }

        return $data;
    }

    /**
     * Ids are stored and compared in lower case, and a tag that is named twice is one tag.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function withLowerIds(array $data): array
    {
        foreach ($data as $field => $value) {
            if (is_string($value) && Str::endsWith($field, '_id')) {
                $data[$field] = Str::lower($value);
            }
        }
        if (isset($data['tag_ids'])) {
            $data['tag_ids'] = array_values(array_unique(array_map(Str::lower(...), $data['tag_ids'])));
        }
        foreach ($data['lines'] ?? [] as $index => $line) {
            $data['lines'][$index] = Arr::map($line, fn (mixed $value, string $field) => is_string($value) && ($field === 'id' || Str::endsWith($field, '_id')) ? Str::lower($value) : $value);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function prefixed(array $rules): array
    {
        return ['payload' => ['filled', 'array'], ...Arr::prependKeysWith($rules, 'payload.')];
    }
}
