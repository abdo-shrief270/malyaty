<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Actions\ChangePreferences;
use App\Modules\Notifications\Http\Requests\ChangePreferencesRequest;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Notifications\Support\Preferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What a member is told about in this workspace. Without a permission: it changes nothing for anybody else. */
final class PreferenceController
{
    public function __construct(private readonly NotificationTypes $types) {}

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->answer($user);
    }

    public function update(ChangePreferencesRequest $request, ChangePreferences $change): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $change->handle($user->id, $request->channels(), $request->daysBefore());

        return $this->answer($user);
    }

    private function answer(User $user): JsonResponse
    {
        $preferences = Preferences::of($user->id);
        $groups = [];
        foreach ($this->types->told() as $type) {
            $days = $type->days ?? $preferences->daysBefore();
            $groups[$type->group] ??= [
                'key' => $type->group,
                'name' => __("{$type->texts}.groups.{$type->group}.name"),
                'description' => trans_choice("{$type->texts}.groups.{$type->group}.description", $days),
                'push' => $preferences->push($type),
                'email' => $preferences->email($type),
            ];
        }
        $hour = fn (string $which): string => sprintf('%02d:00', (int) config("notifications.{$which}_hour"));

        return new JsonResponse(['data' => [
            'groups' => array_values($groups),
            'days_before' => $preferences->daysBefore(),
            'hours' => ['from' => $hour('from'), 'to' => $hour('to')],
            'digests' => ['weekly' => $preferences->digest(NotificationPreference::WEEKLY), 'monthly' => $preferences->digest(NotificationPreference::MONTHLY)],
            'email' => ['is_verified' => $user->hasVerifiedEmail()],
        ]]);
    }
}
