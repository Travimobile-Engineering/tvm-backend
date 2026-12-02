<?php

namespace App\Models\Emf;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $role_key
 * @property string $name
 * @property string|null $description
 * @property string|null $category
 * @property array<int, string>|null $permissions
 * @property bool $is_system
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Officer|null $creator
 */
class EmfRole extends Model
{
    protected $table = 'emf_roles';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'role_key', 'name', 'description', 'category', 'permissions', 'is_system', 'created_by'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'is_system' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Officer, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Officer::class, 'created_by');
    }

    public function resolveRouteBinding($value, $field = null): ?self
    {
        return static::query()
            ->where('id', $value)
            ->orWhere('role_key', $value)
            ->first();
    }
}
