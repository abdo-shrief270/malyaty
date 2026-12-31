<?php

namespace App\Modules\Feedback\Support;

/** Rules for what people type: valid UTF-8 without control characters, on one line or over several. */
final class TypedText
{
    public const string LINE = 'regex:/\A\P{Cc}+\z/u';

    public const string TEXT = 'regex:/\A[^\p{Cc}\t\n\r]*+(?:[\t\n\r][^\p{Cc}\t\n\r]*+)*+\z/u';
}
