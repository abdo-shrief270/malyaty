<?php

return [
    // On the PDF.
    'title' => 'Invoice',
    'draft' => 'Draft',
    'cancelled' => 'Cancelled',
    'to' => 'To',
    'date' => 'Date',
    'pay_by' => 'Please pay by',
    'for' => 'For',
    'quantity' => 'Quantity',
    'price' => 'Price',
    'total' => 'Total',
    'subtotal' => 'Subtotal',
    'discount' => 'Discount',
    'paid' => 'Paid',
    'to_pay' => 'Total to pay',
    'how_to_pay' => 'How to pay',
    'notes' => 'Notes',

    // What the client owes, in the lists of the app.
    'due_title' => 'Invoice :number',

    'mail' => [
        'subject' => 'Invoice :number from :business',
        'intro' => 'Hello :client, here is your invoice from :business.',
        'number' => 'Invoice',
        'to_pay' => 'Total to pay',
        'pay_by' => 'Please pay by',
        'attached' => 'The invoice is attached as a PDF. Reply to this email to reach :sender.',
        'through' => ':sender (:email) sent this through :app.',
    ],
];
