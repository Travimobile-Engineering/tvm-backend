<?php

namespace App\Models\Emf;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $duty_roster_id
 * @property string $officer_id
 * @property string $member_role
 * @property string $status
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DutyRoster|null $roster
 * @property-read Officer|null $officer
 */
class DutyRosterMember extends Model
{
    protected $table = 'emf_duty_roster_members';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'duty_roster_id', 'officer_id', 'member_role', 'status', 'notes'];

    /**
     * @return BelongsTo<DutyRoster, $this>
     */
    public function roster(): BelongsTo
    {
        return $this->belongsTo(DutyRoster::class, 'duty_roster_id');
    }

    /**
     * @return BelongsTo<Officer, $this>
     */
    public function officer(): BelongsTo
    {
        return $this->belongsTo(Officer::class, 'officer_id');
    }
}
