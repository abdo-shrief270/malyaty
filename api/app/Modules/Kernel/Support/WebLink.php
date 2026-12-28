<?php

namespace App\Modules\Kernel\Support;

use App\Modules\Kernel\Http\Middleware\SetLocale;

/**
 * A link into the web app, for emails. The web app serves its default language without a prefix and every other
 * language under `/<locale>`, so the page opens in the language of the email that brought the reader there.
 */
final class WebLink
{
    /**
     * @param  string  $path  a path of the web app, starting with a slash; it may have a query
     * @param  string  $locale  the language of the email
     */
    public static function to(string $path, string $locale): string
    {
        $prefixed = in_array($locale, SetLocale::LOCALES, true) && $locale !== config('product.web_default_locale');

        return config('product.web_url').($prefixed ? '/'.$locale : '').$path;
    }
}
