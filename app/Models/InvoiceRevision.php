<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One correction of a shop invoice. Never edited or deleted. */
class InvoiceRevision extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = [
        'lines_before' => 'array', 'lines_after' => 'array', 'changes' => 'array', 'released' => 'array',
        'created_at' => 'datetime',
    ];

    public function invoice() { return $this->belongsTo(Invoice::class); }
    public function user() { return $this->belongsTo(User::class); }
}
