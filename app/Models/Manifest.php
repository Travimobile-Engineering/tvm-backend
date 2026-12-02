<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $trip_id
 * @property string|null $status
 * @property-read Trip $trip
 */
class Manifest extends Model
{
    protected $fillable = [
        'trip_id',
        'status',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}
