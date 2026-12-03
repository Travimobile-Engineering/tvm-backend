<?php

namespace App\Models\Emf;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $category
 * @property string $name
 * @property string|null $state_code
 * @property string|null $lga_id
 * @property string $latitude
 * @property string $longitude
 * @property string|null $address
 * @property string $source
 * @property string|null $source_ref
 * @property array<string, mixed>|null $metadata
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lga|null $lga
 * @property-read State|null $state
 */
class Poi extends Model
{
    protected $table = 'emf_pois';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'category', 'name', 'state_code', 'lga_id', 'latitude', 'longitude', 'address', 'source', 'source_ref', 'metadata', 'is_active'];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'metadata' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Lga, $this>
     */
    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class, 'lga_id');
    }

    /**
     * @return BelongsTo<State, $this>
     */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class, 'state_code');
    }

    /**
     * @param  Builder<Poi>  $query
     * @return Builder<Poi>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
