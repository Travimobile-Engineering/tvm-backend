<?php

namespace App\Models\Emf;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $officer_id
 * @property string $credential_id
 * @property string $public_key
 * @property string $algorithm
 * @property int $sign_count
 * @property array<int, string>|null $transports
 * @property string|null $aaguid
 * @property string|null $device_name
 * @property bool $backed_up
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Officer|null $officer
 */
class Passkey extends Model
{
    protected $table = 'emf_passkeys';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'officer_id', 'credential_id', 'public_key', 'algorithm', 'sign_count',
        'transports', 'aaguid', 'device_name', 'backed_up', 'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'transports' => 'array',
            'backed_up' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Officer, $this>
     */
    public function officer(): BelongsTo
    {
        return $this->belongsTo(Officer::class, 'officer_id');
    }
}
