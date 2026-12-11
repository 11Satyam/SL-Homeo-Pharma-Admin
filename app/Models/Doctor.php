<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Doctor extends Model
{
    protected $guarded = ['id'];

    public function distributor() { return $this->belongsTo(Distributor::class); }
    public function visits() { return $this->hasMany(DoctorVisit::class); }

    /** Fields that may be updated from the field app. */
    protected $fillable = ['distributor_id', 'name', 'qualification', 'phone', 'email', 'specialization', 'clinic', 'area', 'address', 'status', 'created_by'];

    /** Same phone, or the same name in the same area, under one distributor is almost always the same doctor. */
    public static function duplicateOf(int $distributorId, string $name, ?string $area, ?string $phone): ?self
    {
        return static::where('distributor_id', $distributorId)
            ->where(fn ($q) => $q->when($phone, fn ($q) => $q->orWhere('phone', $phone))
                ->orWhere(fn ($q) => $q->whereRaw('LOWER(name) = ?', [Str::lower(trim($name))])
                    ->where(fn ($q) => $area !== null && $area !== '' ? $q->whereRaw('LOWER(area) = ?', [Str::lower(trim($area))]) : $q->whereNull('area'))))
            ->first();
    }
}
