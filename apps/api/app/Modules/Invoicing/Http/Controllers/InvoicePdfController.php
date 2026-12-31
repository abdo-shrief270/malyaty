<?php

namespace App\Modules\Invoicing\Http\Controllers;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\InvoicePdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class InvoicePdfController
{
    public function __invoke(string $id, InvoicePdf $pdf): Response
    {
        $invoice = Invoice::query()->findOrFail($id);
        Gate::authorize('view', $invoice);

        return new Response($pdf->render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.InvoicePdf::fileName($invoice).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
