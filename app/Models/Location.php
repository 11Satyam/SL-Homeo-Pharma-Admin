<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Location extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['archived_at' => 'datetime'];

    /** The company warehouse's old name "Main Warehouse" is always shown as "SL Pharma Warehouse", even before the rename migration runs. */
    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn ($v) => is_string($v) && strtolower(trim($v)) === 'main warehouse' ? self::MAIN_WAREHOUSE_NAME : $v);
    }

    public function distributor() { return $this->belongsTo(Distributor::class); }
    public function balances() { return $this->hasMany(StockBalance::class); }

    public const MAIN_WAREHOUSE_NAME = 'SL Pharma Warehouse';

    /**
     * The warehouse every transfer is sent from: the active warehouse named "SL Pharma Warehouse" (or its old
     * name "Main Warehouse"), or, if none is named that, the oldest active warehouse. Null when none exists yet.
     */
    public static function mainWarehouse(): ?self
    {
        return static::where('type', 'warehouse')->whereNull('archived_at')
            ->orderByRaw("CASE WHEN LOWER(name) IN ('sl pharma warehouse', 'main warehouse') THEN 0 ELSE 1 END")->orderBy('id')->first();
    }

    public static function system(string $type): self
    {
        return static::firstOrCreate(['type' => $type, 'distributor_id' => null], ['name' => ucfirst($type)]);
    }
}
