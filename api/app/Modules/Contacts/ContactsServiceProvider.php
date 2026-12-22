<?php

namespace App\Modules\Contacts;

use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\ContactUsage;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class ContactsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add their checks from their own providers.
        $this->app->singleton(ContactUsage::class);
    }

    public function boot(): void
    {
        // Both are also the `subject_type` in the activity log.
        Relation::morphMap(['contact' => Contact::class]);
        $this->app->make(AttachableTypes::class)->register('due', Due::class, 'contacts');
    }
}
