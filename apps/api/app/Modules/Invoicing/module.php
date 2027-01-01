<?php

use App\Modules\Invoicing\InvoicingServiceProvider;

// Invoices to clients, as a PDF and by email (WP-204). No taxes. README.md has the life of an invoice and the lock order.
return [
    'key' => 'invoicing',
    'requires' => ['tenancy', 'attachments', 'contacts', 'transactions', 'projects', 'dashboard', 'notifications'],
    'permissions' => [
        'invoicing.view',
        'invoicing.create',
        // Changing a draft, issuing, sending, cancelling, and, with `transactions.create`, noting that it is paid. This and
        // `delete` reach the invoices the member made; `manage` makes that everybody's, and is for the settings too.
        'invoicing.update',
        'invoicing.delete',
        'invoicing.manage',
    ],
    'nav' => [
        ['key' => 'invoices', 'route' => '/app/invoices', 'icon' => 'file-text', 'order' => 50, 'permission' => 'invoicing.view'],
    ],
    'widgets' => [
        // What clients still have to pay, and the five invoices whose day comes first.
        ['key' => 'invoices_unpaid', 'size' => 'md', 'permission' => 'invoicing.view'],
    ],
    'quick_actions' => ['invoice.create'],
    'providers' => [InvoicingServiceProvider::class],
];
