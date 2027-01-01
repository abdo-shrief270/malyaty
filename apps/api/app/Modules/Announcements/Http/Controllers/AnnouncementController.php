<?php

namespace App\Modules\Announcements\Http\Controllers;

use App\Modules\Announcements\Actions\NoteAnnouncement;
use App\Modules\Announcements\Support\AnnouncementsFor;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AnnouncementController
{
    public function current(Request $request, AnnouncementsFor $announcements): JsonResponse
    {
        $announcement = $announcements->current($this->user($request));

        return new JsonResponse(['data' => $announcement === null ? null : [
            'id' => $announcement->id,
            'text' => ['ar' => $announcement->text_ar, 'en' => $announcement->text_en],
            'opens' => $announcement->opens,
            'ends_at' => $announcement->ends_at?->toIso8601ZuluString(),
        ]]);
    }

    public function seen(Request $request, string $id, NoteAnnouncement $note): Response
    {
        $note->handle($this->user($request), $id, closed: false);

        return response()->noContent();
    }

    public function close(Request $request, string $id, NoteAnnouncement $note): Response
    {
        $note->handle($this->user($request), $id, closed: true);

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
