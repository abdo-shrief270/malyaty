<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Changes what is on every invoice from now on. The issued ones keep their copy. */
final class UpdateInvoiceSettings
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * @param  array{business_name?: string|null, tagline?: string|null, address?: string|null, payment_details?: string|null, default_notes?: string|null, default_language?: string, due_days?: int, prefix?: string|null, next_number?: int, digits?: int}  $data  only what changes
     */
    public function handle(array $data): InvoiceSettings
    {
        return DB::transaction(function () use ($data): InvoiceSettings {
            $settings = InvoiceSettings::locked();
            $settings->fill($data);
            $settings->prefix = $data['prefix'] ?? (array_key_exists('prefix', $data) ? '' : $settings->prefix);
            $changes = ActivityLogger::changes($settings);
            // Texts that are not in the log by themselves.
            $also = array_values(array_intersect($settings->getHidden(), array_keys($settings->getDirty())));
            if ($also !== []) {
                $changes['also_changed'] = $also;
            }
            if ($changes !== []) {
                $settings->save();
                $this->activity->record('invoice_settings.updated', $settings, $changes);
            }

            return $settings;
        });
    }
}
