<?php

namespace App\Modules\Announcements\Http\Controllers;

use App\Modules\Announcements\Actions\DeleteAnnouncement;
use App\Modules\Announcements\Actions\SaveAnnouncement;
use App\Modules\Announcements\Http\Requests\SaveAnnouncementRequest;
use App\Modules\Announcements\Http\Resources\AdminAnnouncementResource;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AdminAnnouncementController
{
    public function index(Request $request): JsonResponse
    {
        return CursorPage::respond($this->announcements()->orderByDesc('created_at'), $request, AdminAnnouncementResource::class);
    }

    public function show(string $id): AdminAnnouncementResource
    {
        return new AdminAnnouncementResource($this->announcements()->findOrFail($id));
    }

    public function store(SaveAnnouncementRequest $request, SaveAnnouncement $save): JsonResponse
    {
        return $this->show($save->handle($this->admin($request), null, $request->fields()))->response()->setStatusCode(201);
    }

    public function update(SaveAnnouncementRequest $request, string $id, SaveAnnouncement $save): AdminAnnouncementResource
    {
        return $this->show($save->handle($this->admin($request), $id, $request->fields()));
    }

    public function destroy(Request $request, string $id, DeleteAnnouncement $delete): Response
    {
        $delete->handle($this->admin($request), $id);

        return response()->noContent();
    }

    /** @return Builder<Announcement> */
    private function announcements(): Builder
    {
        return Announcement::query()->withCount(['people as seen_count', 'people as closed_count' => fn (Builder $people) => $people->whereNotNull('closed_at')]);
    }

    private function admin(Request $request): User
    {
        /** @var User $admin */
        $admin = $request->user();

        return $admin;
    }
}
