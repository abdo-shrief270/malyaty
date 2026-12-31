<?php

namespace App\Modules\Onboarding\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Kernel\Money\Money;

/** The answers of the first minute: what they can be, and how the model reads and writes them. */
final class Answers
{
    /** What it is for => [type of the workspace, persona]. */
    public const array PURPOSES = [
        'personal' => ['personal', 'essentials'],
        'freelance' => ['personal', 'freelancer'],
        'business' => ['business', 'business'],
    ];

    /** Custody belongs to a member of a company and is no first account. */
    public const array ACCOUNT_TYPES = [Account::CASH, Account::BANK, Account::WALLET, Account::CREDIT_CARD];

    public const int MAX_ACCOUNTS = 10;

    public function __construct(private readonly Currencies $currencies, private readonly SpokenMoney $money) {}

    /** @return array<string, mixed> the JSON schema of what the model answers with */
    public static function schema(): array
    {
        $text = ['type' => ['string', 'null']];
        $object = fn (array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];

        return $object([
            'purpose' => ['type' => ['string', 'null'], 'enum' => [...array_keys(self::PURPOSES), null]],
            'name' => $text,
            'currency' => $text,
            'accounts' => ['type' => 'array', 'items' => $object([
                'type' => ['type' => 'string', 'enum' => self::ACCOUNT_TYPES],
                'name' => ['type' => 'string'],
                'currency' => $text,
                'amount' => $text,
            ])],
        ]);
    }

    /**
     * What the model answered, made into answers a client can show and send to `complete`. What makes no sense is left out:
     * the questions ask for it.
     *
     * @param  array<string, mixed>  $data
     * @param  string  $usual  the currency when none was said
     * @return array{purpose: string|null, name: string|null, currency: string|null, accounts: list<array{type: string, name: string, currency: string, balance: Money|null}>}
     */
    public function fromModel(array $data, string $usual): array
    {
        $currency = $this->currency($data['currency'] ?? null);
        $accounts = [];
        foreach (array_slice(is_array($data['accounts'] ?? null) ? $data['accounts'] : [], 0, self::MAX_ACCOUNTS) as $account) {
            $name = is_array($account) ? self::line($account['name'] ?? null) : null;
            if ($name === null || ! in_array($account['type'] ?? null, self::ACCOUNT_TYPES, true)) {
                continue;
            }
            $itsCurrency = $this->currency($account['currency'] ?? null) ?? $currency ?? $usual;
            $balance = $this->money->parse($account['amount'] ?? null, $itsCurrency);
            // On a card it is what is owed.
            if ($balance !== null && $account['type'] === Account::CREDIT_CARD) {
                $balance = $balance->absolute()->negated();
            }
            $accounts[] = ['type' => $account['type'], 'name' => $name, 'currency' => $itsCurrency, 'balance' => $balance !== null && AccountRules::fits((string) $balance->amount) ? $balance : null];
        }

        return [
            'purpose' => isset(self::PURPOSES[$data['purpose'] ?? '']) ? $data['purpose'] : null,
            'name' => self::line($data['name'] ?? null),
            'currency' => $currency ?? ($accounts === [] ? null : $usual),
            'accounts' => $accounts,
        ];
    }

    /**
     * The answers so far, as the model is told them.
     *
     * @param  array{purpose?: string|null, name?: string|null, currency?: string|null, accounts?: list<array{type: string, name: string, currency: string, balance?: array{amount: int, currency: string}|null}>}  $answers
     * @return array<string, mixed>
     */
    public function toModel(array $answers): array
    {
        return [
            'purpose' => $answers['purpose'] ?? null,
            'name' => $answers['name'] ?? null,
            'currency' => $answers['currency'] ?? null,
            'accounts' => array_map(fn (array $account) => [
                'type' => $account['type'],
                'name' => $account['name'],
                'currency' => $account['currency'],
                'amount' => isset($account['balance']) ? ltrim($this->money->write(Money::fromArray($account['balance'])), $account['type'] === Account::CREDIT_CARD ? '-' : '') : null,
            ], $answers['accounts'] ?? []),
        ];
    }

    private function currency(mixed $code): ?string
    {
        return is_string($code) && $this->currencies->exists($code) ? $code : null;
    }

    /** One line of text that fits a name, or null. */
    private static function line(mixed $text): ?string
    {
        $text = is_string($text) ? trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $text)) : '';

        return $text === '' ? null : mb_substr($text, 0, 100);
    }
}
