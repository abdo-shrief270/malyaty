<?php

namespace App\Modules\Contacts\Http\Requests;

use App\Modules\Contacts\Support\SearchText;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** For creating and for changing a contact. What the whole contact has to be, such as its roles, is decided by the Action. */
final class SaveContactRequest extends FormRequest
{
    /** Real text over several lines: no control characters but the ones of a line, and nothing that is not UTF-8. */
    public const string TEXT = 'regex:/\A[^\p{Cc}\t\n\r]*+(?:[\t\n\r][^\p{Cc}\t\n\r]*+)*+\z/u';

    /** The same on one line. */
    public const string LINE = 'regex:/\A\P{Cc}+\z/u';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $flag = [$creating ? 'sometimes' : 'filled', 'boolean'];

        return [
            'name' => [$creating ? 'required' : 'filled', 'bail', 'string', 'max:150', self::LINE],
            'phone' => ['sometimes', 'nullable', 'bail', 'string', 'max:60', self::LINE, self::phone(...)],
            'email' => ['sometimes', 'nullable', 'bail', 'string', 'max:254', self::LINE, 'email'],
            'notes' => ['sometimes', 'nullable', 'bail', 'string', 'max:2000', self::TEXT],
            'is_client' => $flag,
            'is_vendor' => $flag,
            'is_employee' => $flag,
            'is_person' => $flag,
            'linked_user_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            ...($creating ? [] : ['is_archived' => $flag]),
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{name?: string, phone?: string|null, email?: string|null, notes?: string|null, is_client?: bool, is_vendor?: bool, is_employee?: bool, is_person?: bool, linked_user_id?: string|null, is_archived?: bool}
     */
    public function fields(): array
    {
        $data = $this->validated();
        foreach (['is_client', 'is_vendor', 'is_employee', 'is_person', 'is_archived'] as $flag) {
            if (isset($data[$flag])) {
                $data[$flag] = $this->boolean($flag);
            }
        }
        if (isset($data['linked_user_id'])) {
            $data['linked_user_id'] = Str::lower($data['linked_user_id']);
        }

        return $data;
    }

    private static function phone(string $attribute, mixed $value, Closure $fail): void
    {
        $phone = SearchText::phone((string) $value);
        if (mb_strlen($phone) > 40 || ! SearchText::isPhone($phone)) {
            $fail((string) __('contacts::errors.phone_invalid'));
        }
    }
}
