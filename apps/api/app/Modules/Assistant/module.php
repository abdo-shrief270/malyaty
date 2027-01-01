<?php

use App\Modules\Assistant\AssistantServiceProvider;

// Claude in the app: a chat that answers from the user's data and prepares changes that the user approves one by one, and a
// look at a month when they ask for it. It has no way of its own to the data: everything is a request to the API of the module
// that owns it, as the member, so there is nothing here to keep in step with their rules. Those modules are core, except
// `multi_currency` and those that may be off; a tool of a module that is off is answered by it. A feature: a company can
// switch it off for everybody.
return [
    'key' => 'assistant',
    'requires' => ['ai', 'tenancy', 'entitlements', 'accounts', 'categories', 'contacts', 'transactions', 'reports', 'attachments', 'feedback'],
    'permissions' => [
        // Chatting. What Claude may read and prepare is what the member may do.
        'assistant.view',
    ],
    // Without a key there is nothing behind it. This is read when the application starts, before the config of the modules.
    'nav' => (string) config('services.anthropic.key') === '' ? [] : [
        ['key' => 'assistant', 'route' => '/app/assistant', 'icon' => 'message-circle', 'order' => 15, 'permission' => 'assistant.view'],
    ],
    'widgets' => (string) config('services.anthropic.key') === '' ? [] : [
        // A box to write in. It has no data.
        ['key' => 'ask_assistant', 'size' => 'full', 'permission' => 'assistant.view'],
        // What Claude wrote about the month. None here either: it is loaded from `GET /assistant/insights`, which support that
        // acts as the user may not read, and it can be asked for from the widget.
        ['key' => 'month_insight', 'size' => 'full', 'permission' => 'assistant.view'],
    ],
    'providers' => [AssistantServiceProvider::class],
];
