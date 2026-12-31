<?php

namespace App\Modules\Currency\Support;

use Illuminate\Support\Facades\DB;

/**
 * Writes the list in database/data/currencies.php into the `currencies` table. Running it again updates the rows; it
 * never removes one, because accounts, transactions and rates may name it.
 */
final class CurrencySeed
{
    public static function run(): void
    {
        $now = now();
        $rows = [];
        foreach (require dirname(__DIR__).'/database/data/currencies.php' as [$code, $minorUnit, $name, $nameAr, $symbol, $symbolAr]) {
            $rows[] = [
                'code' => $code,
                'name' => $name,
                'name_ar' => $nameAr,
                'symbol' => $symbol,
                'symbol_ar' => $symbolAr,
                'minor_unit' => $minorUnit,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('currencies')->upsert($rows, ['code'], ['name', 'name_ar', 'symbol', 'symbol_ar', 'minor_unit', 'updated_at']);
    }
}
