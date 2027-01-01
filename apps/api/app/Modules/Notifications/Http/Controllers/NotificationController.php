<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Notifications\Actions\ReadNotifications;
use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\Telling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** A member's own notifications. Without a permission: nobody can ask for somebody else's. */
final class NotificationController
{
    public function index(Request $request, Telling $telling): JsonResponse
    {
        $filter = $request->validate(['filter' => ['sometimes', 'nullable', 'array'], 'filter.unread' => ['sometimes', 'nullable', Rule::in(['true', 'false'])]])['filter'] ?? [];
        $user = self::user($request);

        $query = self::own($user)
            ->when(($filter['unread'] ?? null) === 'true', fn (Builder $query) => $query->whereNull('read_at'))
            ->when(($filter['unread'] ?? null) === 'false', fn (Builder $query) => $query->whereNotNull('read_at'))
            ->afterQuery(function (Collection $page) use ($telling, $user): void {
                /** @var Collection<int, Notification> $page */
                $telling->read($page, $user);
            });

        return CursorPage::respond($query, $request, NotificationResource::class, ['unread' => self::own($user)->unread()->count()]);
    }

    public function summary(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => ['unread' => self::own(self::user($request))->unread()->count()]]);
    }

    public function read(Request $request, string $id, ReadNotifications $read, Telling $telling): NotificationResource
    {
        $user = self::user($request);
        $notification = self::own($user)->findOrFail(Str::lower($id));
        $read->one($notification);
        $telling->read([$notification], $user);

        return new NotificationResource($notification);
    }

    public function readAll(Request $request, ReadNotifications $read): JsonResponse
    {
        $upTo = $request->validate(['up_to' => ['sometimes', 'bail', 'string', 'ulid']])['up_to'] ?? null;

        return new JsonResponse(['data' => ['unread' => $read->all(self::user($request)->id, $upTo === null ? null : Str::lower($upTo))]]);
    }

    /**
     * @return Builder<Notification>
     */
    private static function own(User $user): Builder
    {
        return Notification::query()->where('user_id', $user->id);
    }

    private static function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
