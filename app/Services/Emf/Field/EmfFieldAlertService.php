<?php

namespace App\Services\Emf\Field;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Alert;
use App\Models\Emf\AlertAction;
use App\Models\Emf\FieldCheckSeat;
use App\Models\Emf\Manifest as EmfManifest;
use App\Models\Emf\ManifestPassenger;
use App\Models\Emf\Officer;
use App\Models\Manifest as RoadManifest;
use App\Models\TripBookingPassenger;
use App\Services\Emf\EmfAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EmfFieldAlertService
{
    public function __construct(
        private readonly EmfAuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(Officer $officer, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $tab = (string) ($filters['tab'] ?? 'active');
        $query = $this->query($officer, $filters, $tab);

        $total = (clone $query)->count();
        $items = $query->with(['manifest', 'watchlistEntry', 'assignee', 'actions', 'fieldCheckSeat.passenger', 'fieldCheckSeat.fieldCheck.manifest'])
            ->orderByDesc('detected_at')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (Alert $alert): array => $this->contract($alert))->all();

        return [
            'tab' => $tab,
            'counts' => [
                'active' => (clone $this->query($officer, $filters, 'active'))->count(),
                'resolved' => (clone $this->query($officer, $filters, 'resolved'))->count(),
            ],
            'data' => $items,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'totalItems' => $total,
                'totalPages' => max(1, (int) ceil($total / $pageSize)),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Alert $alert): array
    {
        $alert->load(['manifest.passengers', 'watchlistEntry', 'assignee', 'actions.actor', 'fieldCheckSeat.passenger', 'fieldCheckSeat.fieldCheck.manifest', 'incident']);

        return $this->contract($alert, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function acknowledge(Alert $alert, Officer $officer, bool $notifyPost, Request $request): array
    {
        if (in_array($alert->status, ['closed', 'dismissed'], true)) {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This alert is already resolved.');
        }

        $alert->forceFill([
            'status' => 'acknowledged',
            'acknowledged_at' => $alert->acknowledged_at ?? now(),
            'assigned_officer_id' => $alert->assigned_officer_id ?? $officer->id,
            'responder_name' => $alert->responder_name ?? $officer->full_name,
            'alert_post' => $notifyPost ? ($officer->dutyPoint->name ?? 'Duty post') : $alert->alert_post,
        ])->save();

        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => $notifyPost ? 'acknowledged_and_post_alerted' : 'acknowledged',
            'note' => $notifyPost ? 'Acknowledged and duty post alerted.' : 'Acknowledged by field officer.',
            'actor_id' => $officer->id,
            'metadata' => ['notifyPost' => $notifyPost],
        ]);
        $this->audit->record($officer, 'field.alert_acknowledged', 'alert', $alert->id, 'Acknowledged '.$alert->alert_number, 'done', [], $request);

        return $this->show($alert->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function clear(Alert $alert, Officer $officer, string $outcome, ?string $note, Request $request): array
    {
        if (! in_array($outcome, ['cleared', 'interrupted', 'withdrawn', 'guest_not_found'], true)) {
            throw NpisApiException::make(422, 'VALIDATION_FAILED', 'Choose a valid resolution outcome.', [
                'fields' => ['outcome' => 'Allowed: cleared, interrupted, withdrawn, guest_not_found'],
            ]);
        }

        $alert->forceFill([
            'status' => 'closed',
            'field_outcome' => $outcome,
            'resolution' => $note ?? 'Resolved in the field app.',
            'acknowledged_at' => $alert->acknowledged_at ?? now(),
        ])->save();

        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => 'cleared',
            'reason' => $outcome,
            'note' => $note,
            'actor_id' => $officer->id,
            'metadata' => ['outcome' => $outcome],
        ]);
        $this->audit->record($officer, 'field.alert_cleared', 'alert', $alert->id, 'Resolved '.$alert->alert_number.' as '.$outcome, 'done', [], $request);

        return $this->show($alert->fresh());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Alert>
     */
    private function query(Officer $officer, array $filters, string $tab): Builder
    {
        $query = Alert::query()
            ->where('state_code', $officer->state_code)
            ->when($filters['dutyPointId'] ?? $officer->duty_point_id, fn (Builder $builder, string $point) => $builder->where('duty_point_id', $point))
            ->when($filters['type'] ?? null, fn (Builder $builder, string $type) => $builder->where('type', $type))
            ->when($filters['search'] ?? null, function (Builder $builder, string $search): void {
                $like = '%'.$search.'%';
                $builder->where(fn (Builder $inner) => $inner->where('title', 'like', $like)->orWhere('alert_number', 'like', $like));
            });

        return $tab === 'resolved'
            ? $query->where(fn (Builder $builder) => $builder->whereIn('status', ['closed', 'dismissed'])->orWhereNotNull('field_outcome'))
            : $query->whereIn('status', ['open', 'acknowledged', 'assigned', 'escalated']);
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(Alert $alert, bool $detail = false): array
    {
        $seat = $alert->fieldCheckSeat;
        $passenger = $seat?->passenger;
        $seatSnapshot = $seat?->identity_snapshot;
        $snapshot = (array) ($seatSnapshot ?? []);
        $checkManifest = $this->checkManifest($alert);
        $manifest = $alert->manifest ?? $seat?->fieldCheck?->manifest;
        $manifestPayload = $this->manifestPayload($manifest, $checkManifest);
        $passengerPayload = $this->passengerPayload($seat, $passenger, $snapshot);
        $slaRemaining = max(0, $alert->sla_seconds - (int) $alert->detected_at->diffInSeconds($alert->acknowledged_at ?? now()));
        $room = $passengerPayload['room'] ?? $seat?->seat;

        $data = [
            'alertId' => $alert->id,
            'alertNumber' => $alert->alert_number,
            'type' => $alert->type,
            'title' => $alert->title,
            'summary' => $alert->summary,
            'status' => $alert->status,
            'confidence' => $alert->confidence,
            'matchRule' => $alert->match_rule,
            'route' => $alert->route,
            'boardingPoint' => $alert->boarding_point,
            'mode' => $alert->mode ?? ($manifestPayload['mode'] ?? null),
            'alertPost' => $alert->alert_post,
            'fieldOutcome' => $alert->field_outcome,
            'detectedAt' => $alert->detected_at->toIso8601String(),
            'raisedAt' => $alert->detected_at->toIso8601String(),
            'acknowledgedAt' => $alert->acknowledged_at?->toIso8601String(),
            'slaRemainingSeconds' => $slaRemaining,
            'slaLabel' => $this->slaLabel($alert, $slaRemaining),
            'hotel' => $this->hotelContract($manifest, $checkManifest),
            'manifest' => $manifestPayload,
            'passenger' => $passengerPayload,
            'guestName' => $passengerPayload['fullName'] ?? null,
            'room' => $room,
            'roomNumber' => $room,
            'ninMasked' => $passengerPayload['ninMasked'] ?? null,
            'subject' => $this->subjectContract($passengerPayload),
            'responder' => $this->responderContract($alert),
            'resolution' => $alert->resolution,
        ];

        if ($detail) {
            $this->attachDetail($alert, $data);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function checkManifest(Alert $alert): ?array
    {
        $manifest = data_get($alert->fieldCheckSeat?->fieldCheck, 'metadata.manifest');

        return is_array($manifest) ? $manifest : null;
    }

    /**
     * @param  array<string, mixed>|null  $checkManifest
     * @return array<string, mixed>|null
     */
    private function manifestPayload(EmfManifest|RoadManifest|null $manifest, ?array $checkManifest): ?array
    {
        if ($manifest !== null) {
            return $this->manifestContract($manifest);
        }

        if ($checkManifest !== null) {
            return $this->snapshotManifestContract($checkManifest);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>|null
     */
    private function passengerPayload(?FieldCheckSeat $seat, ManifestPassenger|TripBookingPassenger|null $passenger, array $snapshot): ?array
    {
        if ($seat === null) {
            return null;
        }

        if ($passenger !== null) {
            return $this->passengerContract($seat, $passenger);
        }

        return $this->snapshotPassengerContract($seat, $snapshot);
    }

    private function slaLabel(Alert $alert, int $slaRemaining): ?string
    {
        if ($alert->status !== 'open') {
            return null;
        }

        return 'SLA '.sprintf('%02d:%02d', intdiv($slaRemaining, 60), $slaRemaining % 60);
    }

    /**
     * @param  array<string, mixed>|null  $passenger
     * @return array<string, mixed>|null
     */
    private function subjectContract(?array $passenger): ?array
    {
        if ($passenger === null) {
            return null;
        }

        return [
            'name' => $passenger['fullName'] ?? null,
            'fullName' => $passenger['fullName'] ?? null,
            'room' => $passenger['room'] ?? null,
            'ninMasked' => $passenger['ninMasked'] ?? null,
            'photoUrl' => $passenger['photoUrl'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function responderContract(Alert $alert): ?array
    {
        if ($alert->assignee === null) {
            return null;
        }

        return [
            'officerId' => $alert->assignee->id,
            'fullName' => $alert->assignee->full_name,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function attachDetail(Alert $alert, array &$data): void
    {
        $data['timeline'] = $alert->actions->sortBy('created_at')->map(fn (AlertAction $action): array => [
            'type' => $action->action,
            'label' => Str::headline($action->action),
            'action' => $action->action,
            'description' => $action->note,
            'note' => $action->note,
            'reason' => $action->reason,
            'actor' => $action->actor->full_name ?? 'System',
            'at' => $action->created_at->toIso8601String(),
        ])->values()->all();
        $data['actions'] = match ($alert->status) {
            'open' => ['acknowledge', 'clear', 'open_manifest'],
            'acknowledged' => ['clear', 'open_manifest'],
            default => ['open_manifest'],
        };
        $data['incident'] = null;

        if ($alert->incident !== null) {
            $data['incident'] = [
                'incidentId' => $alert->incident->id,
                'incidentNumber' => $alert->incident->incident_number,
                'status' => $alert->incident->status,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function snapshotManifestContract(array $manifest): array
    {
        $hotel = is_array($manifest['hotel'] ?? null) ? $manifest['hotel'] : [];
        $property = is_array($manifest['property'] ?? null) ? $manifest['property'] : [];

        return [
            'manifestId' => $manifest['manifestId'] ?? null,
            'manifestNumber' => $manifest['manifestNumber'] ?? null,
            'vehicleRegistration' => $manifest['vehicleRegistration'] ?? null,
            'mode' => $manifest['mode'] ?? null,
            'operator' => $manifest['operator'] ?? $hotel['name'] ?? $property['name'] ?? null,
            'vehicleType' => $manifest['vehicleType'] ?? null,
            'propertyType' => $manifest['propertyType'] ?? $hotel['category'] ?? $property['category'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $checkManifest
     * @return array<string, mixed>|null
     */
    private function hotelContract(EmfManifest|RoadManifest|null $manifest, ?array $checkManifest): ?array
    {
        $hotel = is_array($checkManifest['hotel'] ?? null) ? $checkManifest['hotel'] : [];
        $property = is_array($checkManifest['property'] ?? null) ? $checkManifest['property'] : [];
        $name = $hotel['name'] ?? $checkManifest['hotelName'] ?? $property['name'] ?? null;
        $address = $hotel['address'] ?? $property['address'] ?? null;

        if ((! is_string($name) || $name === '') && $manifest instanceof EmfManifest && $manifest->mode === 'hospitality') {
            $name = $manifest->operator;
            $address ??= $manifest->route_origin;
        }

        if (! is_string($name) || $name === '') {
            return null;
        }

        $hotelId = $hotel['hotelId'] ?? null;

        if ($hotelId === null && $manifest instanceof EmfManifest && $manifest->mode === 'hospitality') {
            $hotelId = EmfFieldHotelService::hotelId($manifest->operator);
        }

        return [
            'hotelId' => $hotelId,
            'name' => $name,
            'address' => $address,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function snapshotPassengerContract(FieldCheckSeat $seat, array $snapshot): array
    {
        return [
            'passengerId' => (string) $seat->manifest_passenger_id,
            'seat' => $seat->seat,
            'room' => $snapshot['room'] ?? $seat->seat,
            'fullName' => $snapshot['name'] ?? null,
            'guestName' => $snapshot['name'] ?? null,
            'status' => $seat->status,
            'sex' => $snapshot['sex'] ?? null,
            'age' => $snapshot['age'] ?? null,
            'ninMasked' => $snapshot['ninMasked'] ?? $this->mask($snapshot['nin'] ?? null),
            'phoneMasked' => $this->mask($snapshot['phone'] ?? null),
            'photoUrl' => $snapshot['photoUrl'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function manifestContract(EmfManifest|RoadManifest $manifest): array
    {
        if ($manifest instanceof RoadManifest) {
            $manifest->loadMissing(['trip.vehicle', 'trip.transitCompany', 'trip.departureRegion', 'trip.destinationRegion']);
            $trip = $manifest->trip;
            $origin = data_get($trip, 'from') ?? data_get($trip, 'departureRegion.name');
            $destination = data_get($trip, 'to') ?? data_get($trip, 'destinationRegion.name');

            return [
                'manifestId' => 'road_'.$manifest->id,
                'manifestNumber' => $trip?->uuid,
                'vehicleRegistration' => $trip?->vehicle?->plate_no,
                'operator' => data_get($trip, 'transitCompany.name') ?? data_get($trip, 'vehicle.name'),
                'mode' => 'road',
                'route' => trim(($origin ?? '').' → '.($destination ?? ''), ' →') ?: null,
            ];
        }

        return [
            'manifestId' => $manifest->id,
            'manifestNumber' => $manifest->manifest_number,
            'vehicleRegistration' => $manifest->vehicle_registration,
            'operator' => $manifest->operator,
            'mode' => $manifest->mode,
            'route' => $manifest->route_origin.' → '.$manifest->route_destination,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function passengerContract(FieldCheckSeat $seat, ManifestPassenger|TripBookingPassenger $passenger): array
    {
        $isEmfPassenger = $passenger instanceof ManifestPassenger;
        $snapshot = (array) ($seat->identity_snapshot ?? []);
        $name = $isEmfPassenger ? $passenger->full_name : ($snapshot['name'] ?? $passenger->name);
        $nin = $isEmfPassenger ? $passenger->nin : ($snapshot['nin'] ?? null);
        $phone = $isEmfPassenger ? $passenger->phone : ($snapshot['phone'] ?? $passenger->phone_number);
        $photoUrl = $isEmfPassenger ? $passenger->photo_url : ($snapshot['photoUrl'] ?? null);

        return [
            'passengerId' => $isEmfPassenger ? $passenger->id : 'pax_road_'.$seat->manifest_passenger_id,
            'seat' => $seat->seat,
            'room' => $isEmfPassenger ? ($passenger->room ?? $seat->seat) : $seat->seat,
            'fullName' => $name,
            'guestName' => $name,
            'status' => $seat->status,
            'sex' => $isEmfPassenger ? $passenger->sex : ($snapshot['sex'] ?? null),
            'age' => $isEmfPassenger ? $passenger->dob?->age : ($snapshot['age'] ?? null),
            'ninMasked' => $this->mask($nin),
            'phoneMasked' => $this->mask($phone),
            'boardingPoint' => $isEmfPassenger ? $passenger->boarding_point : null,
            'photoUrl' => $photoUrl,
            'risk' => $isEmfPassenger ? $passenger->watchlistEntry?->risk : null,
        ];
    }

    private function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('•', max(0, strlen($value) - 4)).substr($value, -4);
    }
}
