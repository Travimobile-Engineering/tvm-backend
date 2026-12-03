<?php

namespace App\Models\Emf;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $duty_point_id
 * @property string $name
 * @property string|null $address
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string $status
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DutyPoint|null $dutyPoint
 */
class DutyPointFacility extends Model
{
    protected $table = 'emf_duty_point_facilities';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'duty_point_id', 'name', 'address', 'latitude', 'longitude', 'status', 'metadata'];

    protected function casts(): array
    {
        return ['latitude' => 'decimal:7', 'longitude' => 'decimal:7', 'metadata' => 'array'];
    }

    /**
     * @return BelongsTo<DutyPoint, $this>
     */
    public function dutyPoint(): BelongsTo
    {
        return $this->belongsTo(DutyPoint::class, 'duty_point_id');
    }
}
