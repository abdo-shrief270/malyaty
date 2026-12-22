<?php

namespace App\Modules\Currency\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An active ISO 4217 currency. A global table, written by migrations only (Support\CurrencySeed).
 *
 * @property string $code
 * @property string $name English
 * @property string $name_ar
 * @property string $symbol
 * @property string $symbol_ar
 * @property int $minor_unit
 */
class Currency extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['minor_unit' => 'integer'];
    }

    public function displayName(): string
    {
        return app()->getLocale() === 'ar' ? $this->name_ar : $this->name;
    }

    public function displaySymbol(): string
    {
        return app()->getLocale() === 'ar' ? $this->symbol_ar : $this->symbol;
    }
}
