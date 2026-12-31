<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Attachments\Actions\AddAttachment;
use App\Modules\Attachments\Actions\DeleteAttachment;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Invoicing\Support\InvoicePdf;
use App\Modules\Invoicing\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Sets the logo or takes it off. The one before is deleted: it is on no invoice any more, as none keeps its PDF. */
final class SetInvoiceLogo
{
    public function __construct(
        private readonly AddAttachment $add,
        private readonly DeleteAttachment $delete,
        private readonly InvoicePdf $pdf,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @throws ApiException `422 validation_failed` on `file`, and what AddAttachment refuses
     */
    public function handle(?UploadedFile $file, string $userId): InvoiceSettings
    {
        if ($file !== null && ! $this->isGood($file)) {
            throw Refused::field('file', 'logo_invalid');
        }

        return DB::transaction(function () use ($file, $userId): InvoiceSettings {
            $settings = InvoiceSettings::locked();
            $old = $settings->logo;
            if ($file === null && $old === null) {
                return $settings;
            }
            $new = $file === null ? null : $this->add->handle($settings, $file, $file->getClientOriginalName(), 'other', $userId);
            $settings->logo_attachment_id = $new?->id;
            $changes = ActivityLogger::changes($settings);
            $settings->save();
            $this->activity->record('invoice_settings.updated', $settings, $changes);
            if ($old !== null) {
                $this->delete->handle($old);
            }

            return $settings->setRelation('logo', $new);
        });
    }

    /** By its content, whatever it is called. The last word has the program that will print it. */
    private function isGood(UploadedFile $file): bool
    {
        if (! $file->isValid() || $file->getSize() > (int) config('invoicing.logo.max_bytes')) {
            return false;
        }
        $picture = $file->getContent();
        $size = @getimagesizefromstring($picture);
        if ($size === false) {
            return false;
        }
        $extension = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg'][$size[2]] ?? null;

        return $extension !== null && max($size[0], $size[1]) <= (int) config('invoicing.logo.max_side') && $this->pdf->takesLogo($picture, $extension);
    }
}
