<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\Refused;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\Gate;

/**
 * One change to many transactions of the acting member, or to none: when one of them is refused, the answer says why for
 * each that is, and nothing has changed. It asks the policy for each one itself, because who may do it is a part of that
 * answer. What the acting member may not see is refused as what does not exist.
 */
final class ChangeManyTransactions
{
    public const array ACTIONS = ['set_category', 'set_contact', 'add_tags', 'remove_tags', 'post', 'submit', 'void', 'delete'];

    public const int MAX = 100;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly TransactionBook $book,
        private readonly UpdateTransaction $update,
        private readonly PostTransaction $post,
        private readonly SubmitTransaction $submit,
        private readonly VoidTransaction $void,
        private readonly DeleteTransaction $delete,
        private readonly EntryCategories $categories,
        private readonly EntryContacts $contacts,
    ) {}

    /**
     * @param  non-empty-list<string>  $ids
     * @param  string  $action  one of ACTIONS
     * @param  array{category_id?: string|null, contact_id?: string|null, tag_ids?: list<string>, reason?: string}  $with  what the action needs
     *
     * @throws ApiException `422 bulk_refused` with `details.errors` by id
     */
    public function handle(array $ids, string $action, array $with): void
    {
        $this->book->together(function () use ($ids, $action, $with): void {
            // All of them at once and in one order, so two requests with the same rows take turns.
            $found = $this->book->lock($ids, withTags: in_array($action, ['add_tags', 'remove_tags'], true));
            $this->ensureWithIsRight($with);

            $errors = $groups = [];
            foreach ($ids as $id) {
                $transaction = $found[$id] ?? null;
                if ($transaction === null) {
                    $errors[$id] = ['code' => 'not_found', 'message' => ApiException::defaultMessage('not_found')];

                    continue;
                }
                // The other side of a transfer that is done, or refused, already.
                if ($transaction->transfer_group_id !== null && ($groups[$transaction->transfer_group_id] ?? false)) {
                    continue;
                }
                $groups[(string) $transaction->transfer_group_id] = true;
                try {
                    $this->change($transaction, $action, $with);
                } catch (ApiException $e) {
                    $errors[$id] = self::reason($e);
                }
            }
            if ($errors !== []) {
                throw ApiException::unprocessable('bulk_refused', __('transactions::errors.bulk_refused'), ['errors' => $errors]);
            }
        });
    }

    /**
     * @param  array{category_id?: string|null, contact_id?: string|null, tag_ids?: list<string>, reason?: string}  $with
     */
    private function change(Transaction $transaction, string $action, array $with): void
    {
        if (Gate::denies(in_array($action, ['void', 'delete'], true) ? 'delete' : 'update', $transaction)) {
            throw $transaction->isTransfer() && $transaction->counterpartFor((string) $this->context->userId()) === null ? Refused::sideHidden() : ApiException::forbidden();
        }

        match ($action) {
            'set_category' => $this->setCategory($transaction, $with['category_id'] ?? null),
            'set_contact' => $this->update->handle($transaction, ['contact_id' => $with['contact_id'] ?? null]),
            'add_tags' => $this->update->handle($transaction, ['tag_ids' => $this->tagsOf($transaction, add: $with['tag_ids'] ?? [])]),
            'remove_tags' => $this->update->handle($transaction, ['tag_ids' => $this->tagsOf($transaction, remove: $with['tag_ids'] ?? [])]),
            'post' => $this->post->handle($transaction),
            'submit' => $this->submit->handle($transaction),
            'void' => $this->void->handle($transaction, $with['reason'] ?? ''),
            'delete' => $this->delete->handle($transaction),
            default => null,
        };
    }

    private function setCategory(Transaction $transaction, ?string $categoryId): void
    {
        if ($transaction->isTransfer()) {
            throw ApiException::unprocessable('transfer_has_no_category', __('transactions::errors.transfer_has_no_category'));
        }
        if ($transaction->lines->count() !== 1) {
            throw ApiException::unprocessable('transaction_is_split', __('transactions::errors.transaction_is_split'));
        }
        $this->update->handle($transaction, ['lines' => [['id' => $transaction->lines->firstOrFail()->id, 'category_id' => $categoryId]]]);
    }

    /**
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @return list<string>
     */
    private function tagsOf(Transaction $transaction, array $add = [], array $remove = []): array
    {
        $tags = array_values(array_diff(array_unique([...$transaction->tags->modelKeys(), ...$add]), $remove));

        return count($tags) <= Transaction::MAX_TAGS ? $tags : throw Refused::field('tag_ids', 'too_many_tags', ['max' => Transaction::MAX_TAGS]);
    }

    /**
     * What is wrong for all of them is wrong with the request, and is not repeated for each id.
     *
     * @param  array{category_id?: string|null, contact_id?: string|null, tag_ids?: list<string>, reason?: string}  $with
     */
    private function ensureWithIsRight(array $with): void
    {
        if (isset($with['category_id'])) {
            // Of either kind: whether it fits is a matter of each transaction.
            $this->categories->one($with['category_id'], Category::query()->whereKey($with['category_id'])->value('kind') ?? Category::EXPENSE);
        }
        if (isset($with['contact_id'])) {
            $this->contacts->one($with['contact_id']);
        }
        if (isset($with['tag_ids']) && count(Tag::query()->whereKey($with['tag_ids'])->lock('for key share')->get(['id'])) !== count($with['tag_ids'])) {
            throw ApiException::unprocessable('validation_failed', details: ['fields' => ['tag_ids' => [__('categories::errors.tags_unknown')]]]);
        }
    }

    /**
     * @return array{code: string, message: string}
     */
    private static function reason(ApiException $e): array
    {
        $fields = $e->details['fields'] ?? null;
        $first = is_array($fields) ? reset($fields) : null;

        // Alone, the field says what is wrong; the general message would not.
        return ['code' => $e->errorCode, 'message' => is_array($first) && is_string($first[0] ?? null) ? $first[0] : $e->getMessage()];
    }
}
