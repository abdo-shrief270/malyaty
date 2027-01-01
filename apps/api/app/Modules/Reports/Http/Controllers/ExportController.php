<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Actions\RequestExport;
use App\Modules\Reports\Files\ReportFiles;
use App\Modules\Reports\Http\Requests\ExportRequest;
use App\Modules\Reports\Http\Resources\ExportResource;
use App\Modules\Reports\Models\ReportExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function store(ExportRequest $request, RequestExport $export): JsonResponse
    {
        $this->context->authorize('reports.view');
        $data = $request->validated();

        return (new ExportResource($export->handle($data['report'], Arr::except($data, ['report', 'format']), $request->asked())))->response()->setStatusCode(202);
    }

    public function show(string $id): ExportResource
    {
        $this->context->authorize('reports.view');

        return new ExportResource($this->find($id));
    }

    public function download(string $id, ReportFiles $files): StreamedResponse
    {
        $this->context->authorize('reports.view');
        $export = $this->find($id);
        if ($export->state() !== ReportExport::READY) {
            throw ApiException::conflict('export_not_ready', __('reports::errors.export_not_ready'));
        }
        try {
            $files->get($export->report)->question($export->params);
        } catch (ApiException) {
            // Whatever they could see when it was made is theirs to see no more.
            throw ApiException::forbidden();
        }
        $disk = Storage::disk((string) $export->disk);
        if (! $disk->exists((string) $export->path)) {
            report(new RuntimeException("The file of export [{$export->id}] is missing on the disk [{$export->disk}]."));

            throw ApiException::notFound();
        }

        return $disk->download((string) $export->path, $export->fileName(), [
            'Content-Type' => $export->format->mime(),
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Only their own, for as long as it is kept. */
    private function find(string $id): ReportExport
    {
        return ReportExport::query()->where('user_id', $this->context->userId())
            ->where(fn (Builder $exports) => $exports->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->findOrFail($id);
    }
}
