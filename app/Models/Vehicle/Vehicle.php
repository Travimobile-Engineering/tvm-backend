<?php

namespace App\Models\Vehicle;

use App\Models\PremiumHireBooking;
use App\Models\PremiumHireRating;
use App\Models\PremiumUpgrade;
use App\Models\TripSchedule;
use App\Models\UnavailableDate;
use App\Models\User;
use App\Models\VehicleImage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string|null $name
 * @property string|null $plate_no
 * @property string|null $type
 * @property int|string|null $capacity
 * @property-read User|null $user
 */
class Vehicle extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'company_id',
        'user_id',
        'brand_id',
        'ac',
        'plate_no',
        'engine_no',
        'chassis_no',
        'type',
        'capacity',
        'year',
        'color',
        'model',
        'air_conditioned',
        'seats',
        'seat_row',
        'seat_column',
        'description',
        'management_type',
        'manufacturer',
        'vehicle_type_id',
    ];

    protected function casts(): array
    {
        return [
            'seats' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tripSchedule()
    {
        return $this->hasOne(TripSchedule::class);
    }

    public function unavailableDates()
    {
        return $this->hasMany(UnavailableDate::class);
    }

    public function vehicleImages()
    {
        return $this->hasMany(VehicleImage::class);
    }

    public function premiumUpgrades()
    {
        return $this->hasMany(PremiumUpgrade::class);
    }

    public function premiumHireBookings()
    {
        return $this->hasMany(PremiumHireBooking::class);
    }

    public function premiumHireRatings()
    {
        return $this->hasMany(PremiumHireRating::class, 'vehicle_id');
    }
}
