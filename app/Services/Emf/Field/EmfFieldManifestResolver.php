<?php

namespace App\Services\Emf\Field;

use App\Models\Emf\Manifest as EmfManifest;
use App\Models\Manifest as RoadManifest;

/**
 * Resolves a field manifest identifier to either an EMF manifest (hotel /
 * local EMF record) or a real transport manifest from the `manifests` table.
 */
class EmfFieldManifestResolver
{
    public function resolve(string $id): EmfManifest|RoadManifest|null
    {
        if (str_starts_with($id, 'road_')) {
            $key = substr($id, 5);

            if ($key === '' || ! ctype_digit($key)) {
                return null;
            }

            return RoadManifest::query()->with([
                'trip.vehicle.user',
                'trip.departureRegion',
                'trip.destinationRegion',
                'trip.transitCompany',
                'trip.tripBookings.tripBookingPassengers',
            ])->find((int) $key);
        }

        return EmfManifest::query()->find($id);
    }
}
