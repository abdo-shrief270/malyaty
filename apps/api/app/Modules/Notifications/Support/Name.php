<?php

namespace App\Modules\Notifications\Support;

/** What somebody called something, as a part of a sentence. */
final class Name
{
    /** From the first Hebrew letter to the last Arabic one, and the two blocks of their presentation forms. */
    private const string RIGHT_TO_LEFT = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFC}]/u';

    /**
     * With marks nobody sees around it when it is not in the script of the sentence. Without them "الإيجار is due today" would stand
     * in the wrong order in the app, on a locked phone and in an email: a text goes the way of its first letter, and the marks
     * keep the name out of that.
     */
    public static function in(string $name): string
    {
        $isPlain = app()->getLocale() === 'ar' ? preg_match('/\A[\p{Arabic}\p{M}\p{Nd} ]+\z/u', $name) === 1 : preg_match(self::RIGHT_TO_LEFT, $name) !== 1;

        return $isPlain ? $name : "\u{2068}{$name}\u{2069}";
    }
}
