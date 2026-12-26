<?php

namespace App\Modules\Contacts\Support;

use Illuminate\Support\Str;
use Normalizer;

/**
 * Text as it is compared and searched, never shown. The folding is that of Categories' Tag::keyOf(), copied because a
 * module does not call another one's model; it belongs in the Kernel, and then this class shrinks to the phone numbers.
 */
final class SearchText
{
    /** Invisible: soft hyphen, zero-width space and non-joiner, direction marks, byte order mark, variation marks. */
    private const string INVISIBLE = '/[\x{00AD}\x{034F}\x{061C}\x{180E}\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FE00}-\x{FE0F}\x{FEFF}]/u';

    /** A zero-width joiner, except between the emoji it makes one picture of (a skin tone may come before it). */
    private const string JOINER = '/(?<![\p{Extended_Pictographic}\x{1F3FB}-\x{1F3FF}])\x{200D}|\x{200D}(?!\p{Extended_Pictographic})/u';

    /** Tashkeel, the small signs of the Quran and tatweel. */
    private const string TASHKEEL = '/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06DC}\x{06DF}-\x{06E4}\x{06E7}\x{06E8}\x{06EA}-\x{06ED}]/u';

    private const array DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** Letters that people write for one another. */
    private const array ALIKE = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه'];

    /** What a phone number is written with, after phone(). */
    private const string PHONE = '/\A[0-9 +().,;\/#*xX-]+\z/';

    /** What two texts are compared and searched by. Empty when nothing visible is left of the text. */
    public static function key(string $text): string
    {
        // Compatibility forms first: they turn into the letters and marks that the next steps look for.
        $key = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;
        $key = mb_convert_case($key, MB_CASE_FOLD_SIMPLE);
        $key = (string) preg_replace([self::INVISIBLE, self::JOINER, self::TASHKEEL], '', $key);

        return Str::squish(strtr($key, self::DIGITS + self::ALIKE));
    }

    /** A phone number as it is stored: with Latin digits and plain dashes, without the marks that a copied one brings along. */
    public static function phone(string $phone): string
    {
        $phone = (string) preg_replace([self::INVISIBLE, '/\p{Pd}/u'], ['', '-'], $phone);

        return Str::squish(strtr($phone, self::DIGITS));
    }

    /** Whether the result of phone() can be a phone number. Short ones are, such as 122 or 16000. */
    public static function isPhone(string $phone): bool
    {
        return preg_match(self::PHONE, $phone) === 1 && strlen(self::digits($phone)) >= 3;
    }

    public static function digits(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }

    /**
     * The LIKE patterns a searched text stands for, its own wildcards taken literally: the text, and its digits alone
     * when it is a part of a phone number, because one person writes the spaces and another does not.
     *
     * @return list<string>
     */
    public static function patterns(string $text): array
    {
        $patterns = ['%'.addcslashes(self::key($text), '\\%_').'%'];
        $phone = self::phone($text);
        if (preg_match(self::PHONE, $phone) === 1 && ($digits = self::digits($phone)) !== '') {
            $patterns[] = '%'.$digits.'%';
        }

        return $patterns;
    }
}
