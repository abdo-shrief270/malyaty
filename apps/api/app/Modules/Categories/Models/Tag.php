<?php

namespace App\Modules\Categories\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Normalizer;

/**
 * A free word on an entry. Two names that look the same are one name (`keyOf`), and a name is used once in a workspace.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $name_key
 * @property string|null $created_by
 * @property Carbon $created_at
 */
class Tag extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const int MAX_LENGTH = 50;

    /** Invisible: soft hyphen, zero-width space and non-joiner, direction marks, byte order mark, variation marks. */
    private const string INVISIBLE = '/[\x{00AD}\x{034F}\x{061C}\x{180E}\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FE00}-\x{FE0F}\x{FEFF}]/u';

    /** A zero-width joiner, except between the emoji it makes one picture of (a skin tone may come before it). */
    private const string JOINER = '/(?<![\p{Extended_Pictographic}\x{1F3FB}-\x{1F3FF}])\x{200D}|\x{200D}(?!\p{Extended_Pictographic})/u';

    /** Tashkeel, the small signs of the Quran and tatweel. */
    private const string TASHKEEL = '/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06DC}\x{06DF}-\x{06E4}\x{06E7}\x{06E8}\x{06EA}-\x{06ED}]/u';

    /** Letters that people write for one another, and the digits. */
    private const array ALIKE = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    protected $fillable = ['name', 'created_by'];

    /**
     * @return HasMany<Taggable, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(Taggable::class);
    }

    /** Whether anything carries it. A list asks for all its tags at once with `withExists('links')`. */
    public function isUsed(): bool
    {
        return (bool) ($this->attributes['links_exists'] ?? $this->links()->exists());
    }

    /** Without spaces and invisible marks around it, and with single spaces inside. */
    public static function clean(string $name): string
    {
        return Str::squish($name);
    }

    /** What two names are compared and searched by. Never shown. Empty when nothing visible is left of the name. */
    public static function keyOf(string $name): string
    {
        // Compatibility forms first: they turn into the letters and marks that the next steps look for.
        $key = Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
        $key = mb_convert_case($key, MB_CASE_FOLD_SIMPLE);
        $key = (string) preg_replace([self::INVISIBLE, self::JOINER, self::TASHKEEL], '', $key);

        return self::clean(strtr($key, self::ALIKE));
    }

    /** Whether it can be the name of a tag: text without control characters, not too long, and not empty as a key. */
    public static function isName(string $name): bool
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return false;
        }
        $name = self::clean($name);

        return mb_strlen($name) <= self::MAX_LENGTH && preg_match('/\p{Cc}/u', $name) === 0 && self::keyOf($name) !== '';
    }

    public function setNameAttribute(string $name): void
    {
        $this->attributes['name'] = self::clean($name);
        $this->attributes['name_key'] = self::keyOf($name);
    }
}
