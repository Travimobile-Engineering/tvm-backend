<?php

namespace App\Models\Npis;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $certificate_id
 * @property string $registration_id
 * @property string $event
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon $occurred_at
 * @property-read Certificate $certificate
 */
class CertificateAccess extends Model
{
    protected $table = 'npis_certificate_accesses';

    protected $fillable = [
        'certificate_id',
        'registration_id',
        'event',
        'ip',
        'user_agent',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Certificate, $this>
     */
    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'certificate_id');
    }
}
