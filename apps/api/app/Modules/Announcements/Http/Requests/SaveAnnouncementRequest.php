<?php

namespace App\Modules\Announcements\Http\Requests;

use App\Modules\Announcements\Models\Announcement;
use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** POST and PATCH: only what is sent changes. What the fields must be together is checked in SaveAnnouncement. */
final class SaveAnnouncementRequest extends FormRequest
{
    /** A page of the app and nothing else: no address elsewhere, no `//`, no `..`, no query. */
    private const string PAGE = 'regex:~\A/app(?:/[A-Za-z0-9-]+)+\z~';

    /** A moment says its timezone. */
    private const string MOMENT = 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})\z/';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $text = ['sometimes', 'nullable', 'bail', 'string', 'max:200', TypedText::LINE];
        $moment = ['sometimes', 'nullable', 'bail', 'string', self::MOMENT, 'date', 'after:2020-01-01', 'before:2100-01-01'];

        return [
            'text_ar' => $text,
            'text_en' => $text,
            'audience' => ['sometimes', 'required', 'string', Rule::in(array_keys(Announcement::AUDIENCES))],
            'opens' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', self::PAGE],
            'starts_at' => $moment,
            'ends_at' => $moment,
            'is_published' => ['sometimes', 'required', 'boolean'],
            'ends_now' => $this->isMethod('PATCH') ? ['sometimes', 'bail', 'boolean', 'accepted', 'missing_with:ends_at'] : ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public function fields(): array
    {
        $data = $this->validated();
        foreach (['starts_at', 'ends_at'] as $moment) {
            if (isset($data[$moment])) {
                $data[$moment] = Carbon::parse($data[$moment])->utc()->startOfSecond();
            }
        }
        if (array_key_exists('is_published', $data)) {
            $data['is_published'] = $this->boolean('is_published');
        }
        if (array_key_exists('ends_now', $data)) {
            $data['ends_now'] = $this->boolean('ends_now');
        }

        return $data;
    }
}
