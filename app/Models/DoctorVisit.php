<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A doctor visit reported from the field app. Coordinates are device-reported, never "verified". Never edited. */
class DoctorVisit extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['visited_at' => 'datetime', 'client_visited_at' => 'datetime', 'latitude' => 'float', 'longitude' => 'float', 'accuracy_m' => 'float'];

    public function doctor() { return $this->belongsTo(Doctor::class); }
    public function user() { return $this->belongsTo(User::class); }
    public function distributor() { return $this->belongsTo(Distributor::class); }

    public function hasLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
