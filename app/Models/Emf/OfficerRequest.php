<?php

namespace App\Models\Emf;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $officer_id
 * @property string $request_type
 * @property string $status
 * @property string $subject
 * @property string|null $message
 * @property array<string, mixed>|null $payload
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $decision_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Officer|null $officer
 * @property-read Officer|null $reviewer
 */
class OfficerRequest extends Model
{
    protected $table = 'emf_officer_requests';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'officer_id', 'request_type', 'status', 'subject', 'message', 'payload',
        'reviewed_by', 'reviewed_at', 'decision_note',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Officer, $this>
     */
    public function officer(): BelongsTo
    {
        return $this->belongsTo(Officer::class, 'officer_id');
    }

    /**
     * @return BelongsTo<Officer, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Officer::class, 'reviewed_by');
    }
}
