<?php

namespace App\Modules\Kernel\Http\Pagination;

use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\Cursor;
use UnexpectedValueException;

/**
 * Every list endpoint (docs/03-api.md): `?cursor=&limit=` (default 25, max 100) answered as
 * `{ data, meta: { next_cursor } }`. Without an order the list is newest first by id; with one, the id is added as the last column so no two rows tie.
 */
final class CursorPage
{
    public const int DEFAULT_LIMIT = 25;

    public const int MAX_LIMIT = 100;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>|Relation<TModel, covariant Model, mixed>  $query
     * @param  class-string<JsonResource>  $resource
     * @param  array<string, mixed>  $meta  extra `meta` entries, such as `totals`
     */
    public static function respond(BuilderContract $query, Request $request, string $resource, array $meta = []): JsonResponse
    {
        $limit = self::limit($request);
        $cursor = self::cursor($request);

        self::orderUniquely($query);

        try {
            $page = $query->cursorPaginate($limit, ['*'], 'cursor', $cursor);
        } catch (UnexpectedValueException) {
            // A cursor of another list or another sort order.
            throw self::invalidCursor();
        } catch (QueryException $e) {
            // SQLSTATE class 22: the database could not read a value of a cursor written by hand, such as a date.
            throw $cursor !== null && str_starts_with((string) $e->getCode(), '22') ? self::invalidCursor() : $e;
        }

        return new JsonResponse([
            'data' => $resource::collection($page->items())->resolve($request),
            'meta' => [...$meta, 'next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    /**
     * A cursor is a position in the order, so the order has to tell every two rows apart: the key is added as the
     * last column, in the direction of the column before it. Without it, rows that share a sort value at the edge
     * of a page would be skipped.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>|Relation<TModel, covariant Model, mixed>  $query
     */
    private static function orderUniquely(BuilderContract $query): void
    {
        $builder = $query instanceof Relation ? $query->getQuery() : $query;
        $model = $builder->getModel();
        $orders = $builder->getQuery()->orders ?? [];

        $columns = array_column($orders, 'column');
        if (in_array($model->getKeyName(), $columns, true) || in_array($model->getQualifiedKeyName(), $columns, true)) {
            return;
        }

        $last = $orders === [] ? null : $orders[array_key_last($orders)];
        $direction = is_array($last) && ($last['direction'] ?? null) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($model->getQualifiedKeyName(), $direction);
    }

    public static function limit(Request $request): int
    {
        $limit = $request->query('limit', (string) self::DEFAULT_LIMIT);

        if (! is_string($limit) || preg_match('/^\d{1,3}$/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > self::MAX_LIMIT) {
            throw ApiException::unprocessable('validation_failed', details: [
                'fields' => ['limit' => [__('kernel::validation.limit', ['max' => self::MAX_LIMIT])]],
            ]);
        }

        return (int) $limit;
    }

    private static function cursor(Request $request): ?Cursor
    {
        $encoded = $request->query('cursor');
        if ($encoded === null || $encoded === '') {
            return null;
        }

        $cursor = is_string($encoded) ? Cursor::fromEncoded($encoded) : null;
        // A position is made of plain values. Null or a list is written by hand, and the query builder takes neither.
        if ($cursor === null || ! array_all($cursor->toArray(), fn (mixed $value) => is_scalar($value))) {
            throw self::invalidCursor();
        }

        return $cursor;
    }

    private static function invalidCursor(): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: [
            'fields' => ['cursor' => [__('kernel::validation.cursor')]],
        ]);
    }
}
