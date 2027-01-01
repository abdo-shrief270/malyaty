<?php

namespace App\Modules\Kernel\Support;

/**
 * Rules for what people type: valid UTF-8 without control characters, which PostgreSQL refuses or a screen would not show.
 * Put `bail` and `string` before them.
 */
final class TypedText
{
    /** On one line. */
    public const string LINE = 'regex:/\A[^\p{Cc}\p{Zl}\p{Zp}]+\z/u';

    /** Over several lines, and nothing but line breaks between them. */
    public const string LINES = 'regex:/\A[^\p{Cc}]*+(?:[\n\r]++[^\p{Cc}]*+)*+\z/u';

    /** The same with tabs, for what users paste. */
    public const string TEXT = 'regex:/\A[^\p{Cc}]*+(?:[\t\n\r]++[^\p{Cc}]*+)*+\z/u';
}
