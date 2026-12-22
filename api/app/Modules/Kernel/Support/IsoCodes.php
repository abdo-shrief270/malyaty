<?php

namespace App\Modules\Kernel\Support;

use ResourceBundle;

/**
 * Whether a code is an ISO 4217 currency people are paid in, or an ISO 3166 country. For validation: a code that only
 * looks right (`ZZZ`, `QQ`) is refused before it is stored.
 *
 * Countries come from the ICU data of PHP's intl extension. Currencies are a list of our own: ICU also names withdrawn
 * ones (DEM), metals and funds, and learns new ones late, while a workspace can only work in a currency that has rates.
 * The Currency module's table holds exactly these codes, and its tests compare the two.
 */
final class IsoCodes
{
    private const string CURRENCIES = <<<'CODES'
        AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP
        CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG
        HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL
        MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR
        RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD
        TZS UAH UGX USD UYU UZS VED VES VND VUV WST XAF XCD XCG XOF XPF YER ZAR ZMW ZWG
        CODES;

    /** What ICU lists that is no country: "unknown region". */
    private const string UNKNOWN_REGION = 'ZZ';

    public static function isCurrency(mixed $code): bool
    {
        return is_string($code)
            && preg_match('/^[A-Z]{3}$/D', $code) === 1
            && in_array($code, preg_split('/\s+/', self::CURRENCIES) ?: [], true);
    }

    public static function isCountry(mixed $code): bool
    {
        if (! is_string($code) || preg_match('/^[A-Z]{2}$/D', $code) !== 1 || $code === self::UNKNOWN_REGION) {
            return false;
        }

        $data = ResourceBundle::create('en', 'ICUDATA-region', true);
        $entries = $data instanceof ResourceBundle ? $data->get('Countries') : null;

        return $entries instanceof ResourceBundle && $entries->get($code) !== null;
    }
}
