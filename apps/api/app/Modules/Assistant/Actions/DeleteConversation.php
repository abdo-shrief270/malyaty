<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Models\Conversation;

/** Deletes a chat of the member for good. What was saved from it stays, and so does its activity log. */
final class DeleteConversation
{
    public function handle(Conversation $conversation): void
    {
        $conversation->delete();
    }
}
