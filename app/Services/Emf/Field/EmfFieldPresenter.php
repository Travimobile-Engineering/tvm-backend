<?php

namespace App\Services\Emf\Field;

use App\Models\Emf\FieldCheck;
use App\Models\Emf\FieldCheckSeat;
use App\Models\Emf\FieldManifestEvent;
use App\Models\Emf\Manifest as EmfManifest;
use App\Models\Emf\ManifestPassenger;
use App\Models\Manifest as RoadManifest;
use App\Models\TripBooking;
use App\Models\TripBookingPassenger;
use App\Models\User;
use Illuminate\Support\Str;

class EmfFieldPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function manifest(EmfManifest|RoadManifest $manifest, bool $includeTracking = false, bool $includePassengers = false): array
    {
        if ($manifest instanceof RoadManifest) {
            return $this->roadManifest($manifest, $includeTracking, $includePassengers);
        }

        $manifest->loadMissing(['dutyPoint', 'passengers', 'trackingEvents']);

        $passengers = $manifest->passengers;
        $clearedAtBooking = $passengers->whereIn('verdict', ['clear'])->count();
        $flaggedAtBooking = $passengers->whereIn('verdict', ['flagged', 'mismatch', 'unverified'])->count();
        $arrivalLabel = match ($manifest->arrival_status) {
            'in_transit' => 'In transit',
            'arrived' => 'At checkpoint',
            'checked' => 'Checked',
            default => 'Not arrived yet',
        };

        $vehicleType = $manifest->vehicle_type;

        if ($vehicleType === null && $manifest->mode === 'road') {
            $vehicleType = $manifest->operator;
        }

        $property = null;

        if ($manifest->mode === 'hospitality') {
            $roomCount = $manifest->seats ?: $passengers->count();
            $guestCount = $manifest->passenger_count ?: $passengers->count();

            $property = [
                'hotelId' => EmfFieldHotelService::hotelId($manifest->operator),
                'name' => $manifest->operator,
                'address' => $manifest->route_origin,
                'category' => $manifest->property_type,
                'roomCount' => $roomCount,
                'guestCount' => $guestCount,
            ];
        }

        $data = [
            'manifestId' => $manifest->id,
            'manifestNumber' => $manifest->manifest_number,
            'reference' => $manifest->manifest_number,
            'manifestType' => $manifest->mode,
            'mode' => $manifest->mode,
            'operator' => $manifest->operator,
            'hotelName' => $manifest->mode === 'hospitality' ? $manifest->operator : null,
            'hotel' => $property,
            'submittedAt' => $manifest->created_at?->toIso8601String(),
            'guestCount' => $manifest->mode === 'hospitality' ? ($manifest->passenger_count ?: $passengers->count()) : null,
            'roomCount' => $manifest->mode === 'hospitality' ? ($manifest->seats ?: $passengers->count()) : null,
            'category' => $manifest->mode === 'hospitality' ? $manifest->property_type : null,
            'vehicleRegistration' => $manifest->vehicle_registration,
            'vehicleType' => $vehicleType,
            'propertyType' => $manifest->property_type,
            'driverName' => $manifest->driver_name,
            'route' => [
                'origin' => $manifest->route_origin,
                'destination' => $manifest->route_destination,
            ],
            'property' => $property,
            'seats' => $manifest->seats,
            'passengerCount' => $manifest->passenger_count,
            'checkedCount' => $manifest->checked_count,
            'verdict' => $manifest->verdict,
            'arrivalStatus' => $manifest->arrival_status,
            'arrivalStatusLabel' => $arrivalLabel,
            'departedAt' => $manifest->departed_at?->toIso8601String(),
            'expectedArrivalAt' => $manifest->expected_arrival_at?->toIso8601String(),
            'checkedAt' => $manifest->checked_at?->toIso8601String(),
            'clearanceReference' => $manifest->clearance_reference,
            'dutyPoint' => $manifest->dutyPoint ? [
                'dutyPointId' => $manifest->dutyPoint->id,
                'name' => $manifest->dutyPoint->name,
            ] : null,
            'counts' => [
                'listed' => $manifest->passenger_count ?: $passengers->count(),
                'clearedAtBooking' => $clearedAtBooking,
                'flaggedAtBooking' => $flaggedAtBooking,
            ],
        ];

        if ($includeTracking) {
            $events = $manifest->trackingEvents->sortBy('logged_at')->values();
            $last = $events->last();
            $data['tracking'] = [
                'lastEvent' => $last instanceof FieldManifestEvent ? [
                    'eventType' => $last->event_type,
                    'location' => $last->location,
                    'loggedAt' => $last->logged_at->toIso8601String(),
                    'source' => $last->source,
                    'note' => $last->note,
                ] : null,
                'events' => $events->map(fn ($event): array => [
                    'eventType' => $event->event_type,
                    'location' => $event->location,
                    'loggedAt' => $event->logged_at->toIso8601String(),
                    'source' => $event->source,
                    'note' => $event->note,
                ])->all(),
            ];
        }

        if ($includePassengers) {
            $data['passengers'] = $manifest->passengers->sortBy(fn (ManifestPassenger $passenger): int => (int) ($passenger->seat ?? 0))
                ->values()->map(fn (ManifestPassenger $passenger): array => $this->passenger($passenger))->all();
        }

        return $data;
    }

    /**
     * Stable passenger row for manifest-result and passenger-detail screens.
     *
     * @return array<string, mixed>
     */
    public function passenger(ManifestPassenger $passenger): array
    {
        $record = $passenger->nin_record ?? [];
        $status = match (true) {
            in_array($passenger->verdict, ['flagged', 'mismatch', 'unverified'], true) => $passenger->verdict,
            $passenger->checked_at !== null => 'verified',
            default => 'pending',
        };
        $actions = match ($status) {
            'flagged', 'mismatch', 'unverified' => ['resolve', 'escalate', 'reveal', 'flag'],
            'verified' => ['reveal', 'flag'],
            default => ['confirm', 'flag', 'escalate', 'reveal'],
        };

        $dob = $passenger->dob?->format('Y-m-d');
        $recordName = $record['name'] ?? $passenger->full_name;
        $recordDob = $record['dob'] ?? $dob;
        $recordSex = $record['sex'] ?? $passenger->sex;
        $recordPhone = $record['phone'] ?? $passenger->phone;
        $recordPhoto = $record['photoUrl'] ?? $passenger->photo_url;
        $room = $passenger->room ?? $passenger->seat;

        return [
            'passengerId' => $passenger->id,
            'seat' => $passenger->seat,
            'room' => $room,
            'fullName' => $passenger->full_name,
            'guestName' => $passenger->full_name,
            'name' => $passenger->full_name,
            'initials' => $this->initials($passenger->full_name),
            'photoUrl' => $passenger->photo_url,
            'age' => $passenger->dob?->age,
            'sex' => $passenger->sex,
            'verdict' => $passenger->verdict,
            'status' => $status,
            'verificationState' => $status,
            'verification' => $status,
            'ninMasked' => $this->mask($passenger->nin),
            'phoneMasked' => $this->mask($passenger->phone),
            'checkedAt' => $passenger->checked_at?->toIso8601String(),
            'checkInAt' => $passenger->check_in_at?->toIso8601String(),
            'checkInDate' => $passenger->check_in_at?->format('Y-m-d'),
            'checkInTime' => $passenger->check_in_at?->format('H:i'),
            'checkOutAt' => $passenger->check_out_at?->toIso8601String(),
            'checkOutDate' => $passenger->check_out_at?->format('Y-m-d'),
            'booking' => [
                'fullName' => $passenger->full_name,
                'sex' => $passenger->sex,
                'dob' => $dob,
            ],
            'actions' => $actions,
            'identity' => [
                'record' => [
                    'fullName' => $recordName,
                    'name' => $recordName,
                    'sex' => $recordSex,
                    'dob' => $recordDob,
                    'dateOfBirth' => $recordDob,
                    'phoneMasked' => $this->mask($recordPhone),
                    'photoUrl' => $recordPhoto,
                ],
                'manifestRecord' => [
                    'fullName' => $passenger->full_name,
                    'name' => $passenger->full_name,
                    'dob' => $dob,
                    'dateOfBirth' => $dob,
                    'sex' => $passenger->sex,
                    'phone' => $passenger->phone,
                    'phoneMasked' => $this->mask($passenger->phone),
                    'photoUrl' => $passenger->photo_url,
                    'room' => $room,
                    'checkInAt' => $passenger->check_in_at?->toIso8601String(),
                    'checkOutAt' => $passenger->check_out_at?->toIso8601String(),
                ],
                'ninRecord' => [
                    'fullName' => $recordName,
                    'name' => $recordName,
                    'dob' => $recordDob,
                    'dateOfBirth' => $recordDob,
                    'sex' => $recordSex,
                    'phone' => $recordPhone,
                    'phoneMasked' => $this->mask($recordPhone),
                    'photoUrl' => $recordPhoto,
                ],
                'matches' => [
                    'name' => $this->namesMatch($passenger),
                    'dob' => $recordDob === $dob,
                    'sex' => $recordSex === $passenger->sex,
                    'phone' => $recordPhone === $passenger->phone,
                ],
                'age' => $passenger->dob?->age,
                'sex' => $passenger->sex,
                'ninMasked' => $this->mask($passenger->nin),
                'photoUrl' => $passenger->photo_url,
                'verifiedAt' => $passenger->checked_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function passengers(EmfManifest|RoadManifest $manifest): array
    {
        if ($manifest instanceof RoadManifest) {
            return $this->roadPassengers($manifest);
        }

        $manifest->loadMissing('passengers');

        return $manifest->passengers->sortBy(fn (ManifestPassenger $passenger): int => (int) ($passenger->seat ?? 0))
            ->values()->map(fn (ManifestPassenger $passenger): array => $this->passenger($passenger))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function check(FieldCheck $check): array
    {
        $check->loadMissing(['manifest', 'officer', 'seats', 'incident']);
        $counts = $this->counts($check);

        $checkManifest = $check->manifest;
        $manifestPayload = null;

        if ($checkManifest) {
            $manifestPayload = $this->manifest($checkManifest, true);
        } elseif (is_array($check->metadata['manifest'] ?? null)) {
            $manifestPayload = $check->metadata['manifest'];
        }

        return [
            'checkId' => $check->id,
            'checkReference' => $check->check_reference,
            'status' => $check->status,
            'startedAt' => $check->started_at->toIso8601String(),
            'completedAt' => $check->completed_at?->toIso8601String(),
            'clearanceReference' => $check->clearance_reference,
            'vehicleCleared' => $check->vehicle_cleared,
            'hold' => [
                'held' => $check->hold_at !== null,
                'heldAt' => $check->hold_at?->toIso8601String(),
                'heldForSeconds' => $check->hold_at ? max(0, (int) $check->hold_at->diffInSeconds(now())) : 0,
                'reason' => $check->hold_reason,
                'opsRoomNotifiedAt' => $check->hold_at?->toIso8601String(),
                'acknowledgedAt' => $check->hold_acknowledged_at?->toIso8601String(),
                'assignedOfficer' => $check->incident?->responder?->full_name,
                'opsAlertReference' => $check->ops_alert_reference,
                'releasedAt' => $check->released_at?->toIso8601String(),
                'passengersWaiting' => max(0, $counts['listed'] - $counts['present'] - $counts['clearedWithNote']),
            ],
            'counts' => $counts,
            'progress' => $this->progress($counts),
            'manifest' => $manifestPayload,
            'officer' => $check->officer ? [
                'officerId' => $check->officer->id,
                'fullName' => $check->officer->full_name,
                'serviceNumber' => $check->officer->service_number,
                'rank' => $check->officer->rank,
            ] : null,
            'incident' => $check->incident ? [
                'incidentId' => $check->incident->id,
                'incidentNumber' => $check->incident->incident_number,
                'status' => $check->incident->status,
                'reportState' => $check->incident->report_state,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function workspace(FieldCheck $check): array
    {
        $check->loadMissing([
            'manifest',
            'officer',
            'seats.passenger',
            'seats.alert',
            'seats.incident',
            'incident',
        ]);

        $seatData = $check->seats->sortBy(fn (FieldCheckSeat $seat): int => (int) ($seat->seat ?? 0))
            ->values()->map(fn (FieldCheckSeat $seat): array => $this->seat($seat))->all();
        $counts = $this->counts($check);
        $progress = $this->progress($counts);
        $nextSeat = collect($seatData)->firstWhere('status', 'pending');

        return [
            ...$this->check($check),
            'seats' => $seatData,
            'readyToClear' => $progress['readyToClear'],
            'nextSeatId' => is_array($nextSeat) ? ($nextSeat['passengerId'] ?? null) : null,
            'actions' => [
                'confirmSeat',
                'flagSeat',
                'resolveSeat',
                'escalateSeat',
                'holdBus',
                'acknowledgeHold',
                'releaseBus',
                'clearVehicle',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function record(FieldCheck $check): array
    {
        $workspace = $this->workspace($check);
        $timeline = [];

        $timeline[] = [
            'type' => 'check_started',
            'label' => 'Check started',
            'at' => $check->started_at->toIso8601String(),
            'detail' => 'Manifest check started by '.($check->officer->full_name ?? 'officer'),
        ];

        foreach ($check->seats as $seat) {
            if ($seat->confirmed_at) {
                $timeline[] = [
                    'type' => 'seat_confirmed',
                    'label' => 'Seat '.$seat->seat.' confirmed',
                    'at' => $seat->confirmed_at->toIso8601String(),
                    'detail' => $this->seatIdentity($seat)['name'],
                ];
            }
            if ($seat->flagged_at) {
                $timeline[] = [
                    'type' => 'seat_flagged',
                    'label' => 'Seat '.$seat->seat.' flagged',
                    'at' => $seat->flagged_at->toIso8601String(),
                    'detail' => $seat->reason ?? 'Passenger flagged',
                ];
            }
            if ($seat->resolved_at) {
                $timeline[] = [
                    'type' => 'seat_resolved',
                    'label' => 'Seat '.$seat->seat.' resolved',
                    'at' => $seat->resolved_at->toIso8601String(),
                    'detail' => $seat->note,
                ];
            }
        }

        if ($check->hold_at) {
            $timeline[] = [
                'type' => 'bus_held',
                'label' => 'Bus held for Ops room',
                'at' => $check->hold_at->toIso8601String(),
                'detail' => $check->hold_reason,
            ];
        }
        if ($check->released_at) {
            $timeline[] = [
                'type' => 'bus_released',
                'label' => 'Ops room took over — bus released',
                'at' => $check->released_at->toIso8601String(),
                'detail' => $check->incident?->incident_number,
            ];
        }
        if ($check->clearance_reference) {
            $timeline[] = [
                'type' => 'vehicle_cleared',
                'label' => 'Vehicle cleared',
                'at' => $check->completed_at?->toIso8601String(),
                'detail' => $check->clearance_reference,
            ];
        }

        usort($timeline, static fn (array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']));

        return [
            ...$workspace,
            'locked' => $check->completed_at !== null,
            'timeline' => $timeline,
            'incidentReport' => $check->incident ? [
                'incidentId' => $check->incident->id,
                'incidentNumber' => $check->incident->incident_number,
                'status' => $check->incident->status,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function seat(FieldCheckSeat $seat): array
    {
        $identity = $this->seatIdentity($seat);
        $record = $identity['record'];

        return [
            'seatId' => $seat->id,
            'passengerId' => $this->seatPassengerId($seat),
            'seat' => $seat->seat,
            'room' => $identity['room'],
            'fullName' => $identity['name'],
            'initials' => $identity['name'] ? $this->initials($identity['name']) : null,
            'status' => $seat->status,
            'reason' => $seat->reason,
            'note' => $seat->note,
            'checkInAt' => $identity['checkInAt'],
            'checkOutAt' => $identity['checkOutAt'],
            'confirmedAt' => $seat->confirmed_at?->toIso8601String(),
            'flaggedAt' => $seat->flagged_at?->toIso8601String(),
            'resolvedAt' => $seat->resolved_at?->toIso8601String(),
            'alertId' => $seat->alert_id,
            'incidentId' => $seat->incident_id,
            'identity' => [
                'photoUrl' => $identity['photoUrl'],
                'age' => $identity['age'],
                'sex' => $identity['sex'],
                'ninMasked' => $identity['ninMasked'] ?? $this->mask($identity['nin']),
                'phoneMasked' => $this->mask($identity['phone']),
                'confidence' => $identity['confidence'],
                'verifiedAt' => $identity['verifiedAt'],
                'manifestRecord' => [
                    'name' => $identity['name'],
                    'dob' => $identity['dob'],
                    'sex' => $identity['sex'],
                    'phone' => $identity['phone'],
                    'room' => $identity['room'],
                    'checkInAt' => $identity['checkInAt'],
                    'checkOutAt' => $identity['checkOutAt'],
                ],
                'ninRecord' => [
                    'name' => $record['name'] ?? $identity['name'],
                    'dob' => $record['dob'] ?? $identity['dob'],
                    'sex' => $record['sex'] ?? $identity['sex'],
                    'phone' => $record['phone'] ?? $identity['phone'],
                    'photoUrl' => $record['photoUrl'] ?? $identity['photoUrl'],
                ],
                'matches' => [
                    'name' => $this->normalizeName((string) ($record['name'] ?? $identity['name'] ?? '')) === $this->normalizeName((string) ($identity['name'] ?? '')),
                    'dob' => ($record['dob'] ?? $identity['dob']) === $identity['dob'],
                    'sex' => ($record['sex'] ?? $identity['sex']) === $identity['sex'],
                    'phone' => ($record['phone'] ?? $identity['phone']) === $identity['phone'],
                ],
            ],
            'actions' => $this->seatActions($seat),
        ];
    }

    /**
     * @return array{name: string|null, sex: string|null, dob: string|null, phone: string|null, nin: string|null, ninMasked: string|null, photoUrl: string|null, confidence: int|null, age: int|null, room: string|null, checkInAt: string|null, checkOutAt: string|null, verifiedAt: string|null, record: array<string, mixed>}
     */
    private function seatIdentity(FieldCheckSeat $seat): array
    {
        $passenger = $seat->passenger;

        if ($passenger instanceof ManifestPassenger) {
            return [
                'name' => $passenger->full_name,
                'sex' => $passenger->sex,
                'dob' => $passenger->dob?->format('Y-m-d'),
                'phone' => $passenger->phone,
                'nin' => $passenger->nin,
                'ninMasked' => $this->mask($passenger->nin),
                'photoUrl' => $passenger->photo_url,
                'confidence' => $passenger->identity_confidence,
                'age' => $passenger->dob?->age,
                'room' => $passenger->room ?? $seat->seat,
                'checkInAt' => $passenger->check_in_at?->toIso8601String(),
                'checkOutAt' => $passenger->check_out_at?->toIso8601String(),
                'verifiedAt' => $passenger->checked_at?->toIso8601String(),
                'record' => $passenger->nin_record ?? [],
            ];
        }

        $snapshot = (array) ($seat->identity_snapshot ?? []);

        return [
            'name' => $snapshot['name'] ?? null,
            'sex' => $snapshot['sex'] ?? null,
            'dob' => $snapshot['dob'] ?? null,
            'phone' => $snapshot['phone'] ?? null,
            'nin' => $snapshot['nin'] ?? null,
            'ninMasked' => $snapshot['ninMasked'] ?? null,
            'photoUrl' => $snapshot['photoUrl'] ?? null,
            'confidence' => $snapshot['confidence'] ?? null,
            'age' => $snapshot['age'] ?? null,
            'room' => $snapshot['room'] ?? $seat->seat,
            'checkInAt' => $snapshot['checkInAt'] ?? null,
            'checkOutAt' => $snapshot['checkOutAt'] ?? null,
            'verifiedAt' => $snapshot['verifiedAt'] ?? null,
            'record' => [],
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function reveal(FieldCheckSeat $seat, array $fields): array
    {
        $passenger = $seat->passenger;
        $snapshot = (array) ($seat->identity_snapshot ?? []);
        $isEmfPassenger = $passenger instanceof ManifestPassenger;
        $data = [];

        if (in_array('nin', $fields, true)) {
            $data['nin'] = $isEmfPassenger ? $passenger->nin : ($snapshot['nin'] ?? null);
        }
        if (in_array('phone', $fields, true)) {
            $data['phone'] = $isEmfPassenger ? $passenger->phone : ($snapshot['phone'] ?? null);
        }

        return $data;
    }

    /**
     * @return array<string, int>
     */
    public function counts(FieldCheck $check): array
    {
        $seats = $check->seats;

        return [
            'listed' => $check->listed_count ?: $seats->count(),
            'present' => $seats->where('status', 'present')->count(),
            'flagged' => $seats->where('status', 'flagged')->count(),
            'mismatch' => $seats->where('status', 'mismatch')->count(),
            'unverified' => $seats->where('status', 'unverified')->count(),
            'escalated' => $seats->where('status', 'escalated')->count(),
            'clearedWithNote' => $seats->where('status', 'cleared_with_note')->count(),
            'pending' => $seats->where('status', 'pending')->count(),
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<string, int|float|bool>
     */
    public function progress(array $counts): array
    {
        $done = $counts['present'] + $counts['clearedWithNote'];
        $remaining = max(0, $counts['listed'] - $done);
        $blocked = $counts['flagged'] + $counts['mismatch'] + $counts['unverified'] + $counts['escalated'];

        return [
            'total' => $counts['listed'],
            'done' => $done,
            'remaining' => $remaining,
            'blocked' => $blocked,
            'percent' => $counts['listed'] > 0 ? (int) round(($done / $counts['listed']) * 100) : 0,
            'readyToClear' => $counts['listed'] > 0 && $remaining === 0 && $blocked === 0,
        ];
    }

    /**
     * Present a real transport manifest from the `manifests` table.
     *
     * @return array<string, mixed>
     */
    private function roadManifest(RoadManifest $manifest, bool $includeTracking, bool $includePassengers): array
    {
        $manifest->loadMissing([
            'trip.vehicle.user',
            'trip.departureRegion',
            'trip.destinationRegion',
            'trip.transitCompany',
            'trip.tripBookings.tripBookingPassengers',
        ]);

        $trip = $manifest->trip;
        $vehicle = $trip?->vehicle;
        $passengers = $this->roadPassengers($manifest);

        $data = [
            'manifestId' => 'road_'.$manifest->id,
            'manifestNumber' => $trip?->uuid,
            'mode' => 'road',
            'operator' => data_get($trip, 'transitCompany.name') ?? data_get($vehicle, 'name'),
            'vehicleRegistration' => $vehicle?->plate_no,
            'vehicleType' => data_get($vehicle, 'name') ?? data_get($vehicle, 'type'),
            'propertyType' => null,
            'driverName' => $this->driverName($vehicle?->user),
            'route' => [
                'origin' => data_get($trip, 'from') ?? data_get($trip, 'departureRegion.name'),
                'destination' => data_get($trip, 'to') ?? data_get($trip, 'destinationRegion.name'),
            ],
            'property' => null,
            'seats' => $vehicle?->capacity,
            'passengerCount' => count($passengers),
            'checkedCount' => 0,
            'verdict' => 'unverified',
            'arrivalStatus' => 'arrived',
            'arrivalStatusLabel' => 'At checkpoint',
            'departedAt' => null,
            'expectedArrivalAt' => null,
            'checkedAt' => null,
            'clearanceReference' => null,
            'dutyPoint' => null,
            'counts' => [
                'listed' => count($passengers),
                'clearedAtBooking' => 0,
                'flaggedAtBooking' => 0,
            ],
        ];

        if ($includeTracking) {
            $data['tracking'] = ['lastEvent' => null, 'events' => []];
        }

        if ($includePassengers) {
            $data['passengers'] = $passengers;
        }

        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function roadPassengers(RoadManifest $manifest): array
    {
        $trip = $manifest->trip;

        if (! $trip) {
            return [];
        }

        $bookings = TripBooking::query()
            ->whereIn('trip_id', array_values(array_unique(array_filter([(string) $trip->id, (string) $trip->uuid]))))
            ->with('tripBookingPassengers')
            ->get();

        return $bookings
            ->flatMap(fn (TripBooking $booking) => $booking->tripBookingPassengers)
            ->values()
            ->map(fn (TripBookingPassenger $passenger): array => $this->roadPassenger($passenger))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function roadPassenger(TripBookingPassenger $passenger): array
    {
        $name = (string) $passenger->name;
        $sex = $passenger->gender;
        $phone = $passenger->phone_number;

        return [
            'passengerId' => 'pax_road_'.$passenger->id,
            'seat' => $passenger->selected_seat,
            'room' => null,
            'fullName' => $name,
            'initials' => $this->initials($name),
            'photoUrl' => null,
            'age' => null,
            'sex' => $sex,
            'verdict' => 'unverified',
            'status' => 'pending',
            'ninMasked' => null,
            'phoneMasked' => $this->mask($phone),
            'checkedAt' => null,
            'checkInAt' => null,
            'checkOutAt' => null,
            'actions' => ['confirm', 'flag', 'escalate', 'reveal'],
            'identity' => [
                'manifestRecord' => [
                    'name' => $name,
                    'dob' => null,
                    'sex' => $sex,
                    'phone' => $phone,
                    'photoUrl' => null,
                    'room' => null,
                ],
                'ninRecord' => [
                    'name' => $name,
                    'dob' => null,
                    'sex' => $sex,
                    'phone' => $phone,
                    'photoUrl' => null,
                ],
                'matches' => [
                    'name' => true,
                    'dob' => true,
                    'sex' => true,
                    'phone' => true,
                ],
            ],
        ];
    }

    private function driverName(?User $driver): ?string
    {
        $firstName = $driver?->first_name;
        $lastName = $driver?->last_name;
        $name = trim(($firstName ?? '').' '.($lastName ?? ''));

        return $name === '' ? null : $name;
    }

    private function seatPassengerId(FieldCheckSeat $seat): string
    {
        return $seat->passenger_type === TripBookingPassenger::class
            ? 'pax_road_'.$seat->manifest_passenger_id
            : (string) $seat->manifest_passenger_id;
    }

    /**
     * @return list<string>
     */
    private function seatActions(FieldCheckSeat $seat): array
    {
        return match ($seat->status) {
            'pending' => ['confirm', 'flag', 'escalate'],
            'flagged', 'mismatch', 'unverified' => ['resolve', 'escalate', 'reveal'],
            'escalated' => ['reveal'],
            default => ['reveal'],
        };
    }

    private function namesMatch(?ManifestPassenger $passenger): bool
    {
        if (! $passenger instanceof ManifestPassenger) {
            return false;
        }

        $recordName = $passenger->nin_record['name'] ?? $passenger->full_name;

        return $this->normalizeName((string) $recordName) === $this->normalizeName($passenger->full_name);
    }

    private function normalizeName(string $name): string
    {
        return Str::lower(preg_replace('/[^a-z0-9]+/i', '', $name) ?? '');
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        return Str::upper(implode('', array_map(static fn (string $part): string => Str::substr($part, 0, 1), array_slice($parts, 0, 2))));
    }

    private function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $visible = Str::substr($value, -4);

        return str_repeat('•', max(0, strlen($value) - 4)).$visible;
    }
}
