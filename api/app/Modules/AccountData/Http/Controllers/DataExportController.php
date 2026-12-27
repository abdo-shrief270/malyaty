<?php

namespace App\Modules\AccountData\Http\Controllers;

use App\Modules\AccountData\Actions\RequestDataExport;
use App\Modules\AccountData\Http\Resources\DataExportResource;
use App\Modules\AccountData\Models\DataExport;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DataExportController
{
    /** The user's last copy, or null when there is none. */
    public function show(Request $request): JsonResponse
    {
        $export = $this->export($request);

        return response()->json(['data' => $export === null ? null : new DataExportResource($export)]);
    }

    public function store(Request $request, RequestDataExport $start): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new DataExportResource($start->handle($user)))->response()->setStatusCode(202);
    }

    /** A signed address that works for a few minutes. Only the path is signed, so it holds behind the proxy that ends TLS. */
    public function link(Request $request): JsonResponse
    {
        $export = $this->export($request);
        if ($export?->state() !== DataExport::READY) {
            throw ApiException::conflict('export_not_ready', __('account_data::errors.export_not_ready'));
        }
        $expiresAt = now()->addMinutes((int) config('account_data.link_minutes'))->startOfSecond();

        return response()->json(['data' => [
            'url' => url(URL::temporarySignedRoute('data-exports.download', $expiresAt, ['id' => $export->id], absolute: false)),
            'expires_at' => $expiresAt->toIso8601ZuluString(),
        ]]);
    }

    /** The `signed` middleware has checked the link. The account must still be there, and nobody has suspended it. */
    public function download(string $id): StreamedResponse
    {
        $export = DataExport::query()->whereHas('user')->find($id);
        if ($export === null || $export->state() !== DataExport::READY || ! Storage::disk((string) $export->disk)->exists((string) $export->path)) {
            throw ApiException::notFound();
        }
        $name = Str::slug((string) config('app.name')).'-'.$export->created_at->toDateString().'.zip';

        return Storage::disk((string) $export->disk)->download((string) $export->path, $name, [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function export(Request $request): ?DataExport
    {
        return DataExport::query()->where('user_id', $request->user()?->getAuthIdentifier())->first();
    }
}
