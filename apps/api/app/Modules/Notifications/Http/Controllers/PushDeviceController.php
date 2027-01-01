<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\RememberCookie;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Notifications\Actions\RegisterPushDevice;
use App\Modules\Notifications\Http\Requests\RegisterPushDeviceRequest;
use App\Modules\Notifications\Http\Resources\PushDeviceResource;
use App\Modules\Notifications\Jobs\SendTestPush;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Push\Fcm;
use App\Modules\Notifications\Push\PushSender;
use App\Modules\Notifications\Push\WebPush;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** Where a person gets push. Only ever their own, in no workspace. */
final class PushDeviceController
{
    public function config(WebPush $web, Fcm $fcm): JsonResponse
    {
        $key = $web->publicKey();

        return new JsonResponse(['data' => ['web' => $key === null ? null : ['public_key' => $key], 'fcm' => $fcm->options()]]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        return PushDeviceResource::collection(self::own($request)->with('userDevice')->orderByDesc('id')->get());
    }

    public function store(RegisterPushDeviceRequest $request, PushSender $sender, RegisterPushDevice $register): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Without a session or device token to end with, push would go on for ever.
        $device = CompleteSignIn::currentDevice($request, $user) ?? throw ApiException::forbidden();
        $fields = $request->fields();
        if (! $sender->isAvailable($fields['kind'])) {
            throw ApiException::conflict('push_unavailable', __('notifications::errors.push_unavailable'));
        }

        $isRemembered = RememberCookie::device($request, $user)?->is($device) === true;

        return (new PushDeviceResource($register->handle($user, $device, $fields, $isRemembered)))->response()->setStatusCode(200);
    }

    public function destroy(Request $request, string $id): Response
    {
        self::own($request)->findOrFail(Str::lower($id))->delete();

        return response()->noContent();
    }

    public function test(Request $request, string $id): Response
    {
        SendTestPush::dispatch(self::own($request)->findOrFail(Str::lower($id))->id);

        return response()->noContent(202);
    }

    /**
     * @return Builder<PushDevice>
     */
    private static function own(Request $request): Builder
    {
        return PushDevice::query()->live()->where('user_id', $request->user()?->getAuthIdentifier());
    }
}
