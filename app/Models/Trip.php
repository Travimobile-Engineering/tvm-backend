<?php

namespace App\Models;

use App\Enum\TripStatus;
use App\Models\Vehicle\Vehicle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string $uuid
 * @property string|null $from
 * @property string|null $to
 * @property-read User|null $user
 * @property-read Vehicle|null $vehicle
 * @property-read User|null $agent
 * @property-read Collection<int, TripBooking> $tripBookings
 * @property-read RouteSubregion|null $departureRegion
 * @property-read RouteSubregion|null $destinationRegion
 * @property-read TransitCompany|null $transitCompany
 */
class Trip extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'agent_id',
        'uuid',
        'vehicle_id',
        'transit_company_id',
        'departure',
        'destination',
        'departure_date',
        'departure_time',
        'repeat_trip',
        'reoccur_duration',
        'start_date',
        'end_date',
        'trip_days',
        'bus_type',
        'price',
        'bus_stops',
        'type',
        'reason',
        'date_cancelled',
        'status',
        'means',
        'trip_duration',
        'trip_schedule',
        'departure_park',
        'destination_park',
        'zone_id',
    ];

    protected $hidden = [];

    public function getRouteKeyName()
    {
        return 'uuid';
    }

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($trip) {
            $trip->uuid = getRandomNumber();
        });

        static::retrieved(function ($model) {
            $model->from = getRouteStateAndTownNameFromTownId($model->departure);
            $model->to = getRouteStateAndTownNameFromTownId($model->destination);
        });
    }

    protected function casts(): array
    {
        return [
            'trip_days' => 'array',
            'trip_schedule' => 'array',
            'bus_stops' => 'array',
            'date_cancelled' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /**
     * @return HasMany<TripBooking, $this>
     */
    public function tripBookings(): HasMany
    {
        return $this->hasMany(TripBooking::class, 'trip_id');
    }

    /**
     * @return HasOne<Manifest, $this>
     */
    public function manifest(): HasOne
    {
        return $this->hasOne(Manifest::class, 'trip_id');
    }

    /**
     * @return BelongsTo<RouteSubregion, $this>
     */
    public function departureRegion(): BelongsTo
    {
        return $this->belongsTo(RouteSubregion::class, 'departure');
    }

    /**
     * @return BelongsTo<RouteSubregion, $this>
     */
    public function destinationRegion(): BelongsTo
    {
        return $this->belongsTo(RouteSubregion::class, 'destination');
    }

    public function paymentLogs()
    {
        return $this->hasMany(PaymentLog::class, 'trip_id');
    }

    /**
     * @return BelongsTo<TransitCompany, $this>
     */
    public function transitCompany(): BelongsTo
    {
        return $this->belongsTo(TransitCompany::class);
    }

    public static function hasOngoingTrip($id, $userId)
    {
        return self::where('id', $id)
            ->where('user_id', $userId)
            ->where('status', TripStatus::INPROGRESS)
            ->exists();
    }

    protected static function relationArray(): array
    {
        return [
            'user.transitCompany',
            'tripBookings.user',
            'tripBookings.tripBookingPassengers',
            'departureRegion.state',
            'departureRegion.parksWithTransitCompany',
            'destinationRegion.state',
            'destinationRegion.parksWithTransitCompany',
            'manifest',
            'vehicle',
        ];
    }

    public function scopeDefaultWithRelations($query)
    {
        return $query->with(self::relationArray());
    }
}
