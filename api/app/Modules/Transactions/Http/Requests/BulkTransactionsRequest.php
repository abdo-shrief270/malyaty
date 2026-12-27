<?php

namespace App\Modules\Transactions\Http\Requests;

use App\Modules\Transactions\Actions\ChangeManyTransactions;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class BulkTransactionsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $for = fn (string ...$actions): bool => in_array($this->input('action'), $actions, true);

        return [
            'ids' => ['required', 'bail', 'array', 'list', 'max:'.ChangeManyTransactions::MAX],
            'ids.*' => ['bail', 'string', 'ulid'],
            'action' => ['required', Rule::in(ChangeManyTransactions::ACTIONS)],
            // Null takes it off, so it has to be said.
            'category_id' => $for('set_category') ? ['present', 'nullable', 'bail', 'string', 'ulid'] : ['missing'],
            'contact_id' => $for('set_contact') ? ['present', 'nullable', 'bail', 'string', 'ulid'] : ['missing'],
            'tag_ids' => $for('add_tags', 'remove_tags') ? ['required', 'bail', 'array', 'list', 'max:'.Transaction::MAX_TAGS] : ['missing'],
            'tag_ids.*' => ['bail', 'string', 'ulid'],
            'reason' => $for('void') ? ['required', 'bail', 'string', 'max:500', EntryInput::LINE] : ['missing'],
        ];
    }

    /**
     * @return non-empty-list<string> each once
     */
    public function ids(): array
    {
        /** @var non-empty-list<string> $ids */
        $ids = self::lower($this->validated('ids'));

        return $ids;
    }

    /**
     * @return array{category_id?: string|null, contact_id?: string|null, tag_ids?: list<string>, reason?: string}
     */
    public function with(): array
    {
        $id = fn (?string $id): ?string => $id === null ? null : Str::lower($id);

        return match ($this->validated('action')) {
            'set_category' => ['category_id' => $id($this->validated('category_id'))],
            'set_contact' => ['contact_id' => $id($this->validated('contact_id'))],
            'add_tags', 'remove_tags' => ['tag_ids' => self::lower($this->validated('tag_ids'))],
            'void' => ['reason' => $this->string('reason')->toString()],
            default => [],
        };
    }

    /**
     * @param  array<string>  $ids
     * @return list<string>
     */
    private static function lower(array $ids): array
    {
        return array_values(array_unique(array_map(Str::lower(...), $ids)));
    }
}
