<?php

namespace App\Modules\Feedback\Http\Resources;

use Illuminate\Http\Request;

/** One message with all that the panel knows about it: of the workspace that is its name. */
final class AdminFeedbackDetailResource extends AdminFeedbackResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'body' => $this->body,
            'workspace' => $this->workspace === null ? null : ['id' => $this->workspace->id, 'name' => $this->workspace->name],
            'page' => $this->page,
            'platform' => $this->platform,
            'locale' => $this->locale,
            'answer' => $this->answer,
            'answer_emailed' => $this->answer_emailed,
            'admin_note' => $this->admin_note,
        ];
    }
}
