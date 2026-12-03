<?php

namespace App\Services\Emf\Field;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Alert;
use App\Models\Emf\AlertAction;
use App\Models\Emf\FieldCheck;
use App\Models\Emf\FieldCheckSeat;
use App\Models\Emf\FieldManifestEvent;
use App\Models\Emf\Incident;
use App\Models\Emf\IncidentAttachment;
use App\Models\Emf\Manifest as EmfManifest;
use App\Models\Emf\ManifestPassenger;
use App\Models\Emf\Officer;
use App\Models\Manifest as RoadManifest;
use App\Models\TripBooking;
use App\Models\TripBookingPassenger;
use App\Services\Emf\EmfAuditService;
use App\Services\Emf\EmfIncidentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmfFieldCheckService
{
    public function __construct(
        private readonly EmfFieldPresenter $presenter,
        private readonly EmfAuditService $audit,
        private readonly EmfIncidentService $incidents,
    ) {}

    public function start(EmfManifest|RoadManifest $manifest, Officer $officer, Request $request): FieldCheck
    {
        return DB::transaction(function () use ($manifest, $officer, $request): FieldCheck {
            $manifestId = (string) $manifest->id;
            $manifestType = $manifest::class;

            $existing = FieldCheck::query()
                ->where('manifest_id', $manifestId)
                ->where('manifest_type', $manifestType)
                ->whereIn('status', ['in_progress', 'ready', 'on_hold'])
                ->latest('started_at')
                ->first();

            if ($existing) {
                if ($existing->officer_id !== $officer->id) {
                    throw NpisApiException::make(409, 'CHECK_IN_PROGRESS', 'Another officer is already checking this manifest.');
                }

                return $existing->load(['manifest', 'officer', 'seats.passenger', 'incident']);
            }

            $rows = $this->passengerRows($manifest);

            $check = FieldCheck::create([
                'id' => 'fchk_'.Str::lower((string) Str::ulid()),
                'check_reference' => $this->reference('CHK'),
                'manifest_id' => $manifestId,
                'manifest_type' => $manifestType,
                'officer_id' => $officer->id,
                'duty_point_id' => ($manifest instanceof EmfManifest ? $manifest->duty_point_id : null) ?? $officer->duty_point_id,
                'status' => 'in_progress',
                'started_at' => now(),
                'listed_count' => count($rows),
                'metadata' => ['source' => 'field_app'],
            ]);

            foreach ($rows as $row) {
                FieldCheckSeat::create([
                    'id' => 'fseat_'.Str::lower((string) Str::ulid()),
                    'field_check_id' => $check->id,
                    'manifest_passenger_id' => $row['id'],
                    'passenger_type' => $row['type'],
                    'seat' => $row['seat'],
                    'status' => $row['status'],
                    'reason' => $row['reason'],
                    'identity_snapshot' => $row['identity'],
                ]);
            }

            if ($manifest instanceof EmfManifest) {
                $manifest->forceFill(['arrival_status' => 'arrived'])->save();

                FieldManifestEvent::create([
                    'manifest_id' => $manifest->id,
                    'event_type' => 'check_started',
                    'location' => data_get($manifest, 'dutyPoint.name') ?? data_get($officer, 'dutyPoint.name') ?? 'Checkpoint',
                    'logged_at' => now(),
                    'source' => 'manual',
                    'note' => 'Field manifest check started.',
                    'actor_id' => $officer->id,
                ]);
            }

            $this->refreshCounts($check);
            $this->audit->record($officer, 'field.check_started', 'field_check', $check->id, 'Started check '.$check->check_reference.' for '.$this->manifestLabel($manifest), 'done', [], $request);

            return $check->fresh(['manifest', 'officer', 'incident']);
        });
    }

    /**
     * Start a check for a hotel manifest that lives in the hotel-management
     * service, using the field-shaped manifest payload as the snapshot.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function startHotel(string $manifestKey, array $manifest, Officer $officer, Request $request): FieldCheck
    {
        return DB::transaction(function () use ($manifestKey, $manifest, $officer, $request): FieldCheck {
            $existing = FieldCheck::query()
                ->where('manifest_id', $manifestKey)
                ->whereNull('manifest_type')
                ->whereIn('status', ['in_progress', 'ready', 'on_hold'])
                ->latest('started_at')
                ->first();

            if ($existing) {
                if ($existing->officer_id !== $officer->id) {
                    throw NpisApiException::make(409, 'CHECK_IN_PROGRESS', 'Another officer is already checking this manifest.');
                }

                return $existing->load(['manifest', 'officer', 'seats.passenger', 'incident']);
            }

            $guests = is_array($manifest['passengers'] ?? null) ? $manifest['passengers'] : [];

            $check = FieldCheck::create([
                'id' => 'fchk_'.Str::lower((string) Str::ulid()),
                'check_reference' => $this->reference('CHK'),
                'manifest_id' => $manifestKey,
                'manifest_type' => null,
                'officer_id' => $officer->id,
                'duty_point_id' => $officer->duty_point_id,
                'status' => 'in_progress',
                'started_at' => now(),
                'listed_count' => count($guests),
                'metadata' => [
                    'source' => 'field_app',
                    'manifestSource' => 'hotel_management',
                    'manifest' => $manifest,
                ],
            ]);

            foreach ($guests as $guest) {
                if (! is_array($guest)) {
                    continue;
                }

                $room = $guest['room'] ?? $guest['seat'] ?? null;

                FieldCheckSeat::create([
                    'id' => 'fseat_'.Str::lower((string) Str::ulid()),
                    'field_check_id' => $check->id,
                    'manifest_passenger_id' => (string) ($guest['passengerId'] ?? ''),
                    'passenger_type' => null,
                    'seat' => $room,
                    'status' => 'pending',
                    'reason' => null,
                    'identity_snapshot' => [
                        'name' => $guest['fullName'] ?? null,
                        'sex' => $guest['sex'] ?? null,
                        'dob' => $guest['dob'] ?? null,
                        'phone' => $guest['phone'] ?? null,
                        'nin' => null,
                        'ninMasked' => $guest['ninMasked'] ?? null,
                        'photoUrl' => $guest['photoUrl'] ?? null,
                        'confidence' => null,
                        'age' => $guest['age'] ?? null,
                        'room' => $room,
                        'checkInAt' => $guest['checkInAt'] ?? null,
                        'checkOutAt' => $guest['checkOutAt'] ?? null,
                    ],
                ]);
            }

            $this->refreshCounts($check);
            $this->audit->record($officer, 'field.check_started', 'field_check', $check->id, 'Started check '.$check->check_reference.' for '.((string) ($manifest['manifestNumber'] ?? $manifestKey)), 'done', [], $request);

            return $check->fresh(['manifest', 'officer', 'seats.passenger', 'incident']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function show(FieldCheck $check): array
    {
        return $this->presenter->workspace($check);
    }

    /**
     * @return array<string, mixed>
     */
    public function record(FieldCheck $check): array
    {
        return $this->presenter->record($check);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function confirm(FieldCheck $check, string $passenger, array $payload, Officer $officer, Request $request): array
    {
        $seat = $this->seat($check, $passenger);
        $hadIssue = in_array($seat->status, ['mismatch', 'unverified', 'flagged'], true);
        $note = $payload['note'] ?? null;
        $status = $hadIssue || $note ? 'cleared_with_note' : 'present';

        $seat->forceFill([
            'status' => $status,
            'note' => $note ?? $seat->note,
            'confirmed_at' => now(),
            'reason' => null,
        ])->save();

        $this->markPassenger($seat, ['verdict' => 'clear', 'checked_at' => now()]);
        $this->closeSeatAlert($seat, 'cleared', 'Passenger confirmed at the checkpoint.');
        $this->refreshCounts($check);
        $this->audit->record($officer, 'field.seat_confirmed', 'field_check', $check->id, 'Confirmed seat '.$seat->seat, 'done', [], $request);

        return [
            'message' => 'Seat '.$seat->seat.' confirmed.',
            'seat' => $this->presenter->seat($seat->fresh()),
            'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function flag(FieldCheck $check, string $passenger, array $payload, Officer $officer, Request $request): array
    {
        $seat = $this->seat($check, $passenger);
        $reason = (string) $payload['reason'];
        $status = match ($reason) {
            'name_mismatch' => 'mismatch',
            'unverified_id' => 'unverified',
            default => 'flagged',
        };
        $this->markPassenger($seat, ['verdict' => $status]);

        $alert = $this->createSeatAlert($check, $seat, $reason, (string) ($payload['note'] ?? ''), $status);
        $seat->forceFill([
            'status' => $status,
            'reason' => $reason,
            'note' => $payload['note'] ?? null,
            'flagged_at' => now(),
            'alert_id' => $alert->id,
        ])->save();
        $this->refreshCounts($check);
        $this->audit->record($officer, 'field.seat_flagged', 'field_check', $check->id, 'Flagged seat '.$seat->seat.' — '.$reason, 'warning', ['alertId' => $alert->id], $request);

        return [
            'message' => 'Seat '.$seat->seat.' flagged successfully.',
            'reason' => $reason,
            'alertId' => $alert->id,
            'alertNumber' => $alert->alert_number,
            'seat' => $this->presenter->seat($seat->fresh()),
            'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function resolve(FieldCheck $check, string $passenger, array $payload, Officer $officer, Request $request): array
    {
        $seat = $this->seat($check, $passenger);

        if (! in_array($seat->status, ['flagged', 'mismatch', 'unverified', 'escalated'], true)) {
            throw NpisApiException::make(409, 'INVALID_STATE', 'This seat is not waiting for a resolution.');
        }

        $seat->forceFill([
            'status' => 'cleared_with_note',
            'note' => $payload['note'] ?? 'Resolved by field officer.',
            'resolved_at' => now(),
            'resolved_by' => $officer->id,
        ])->save();
        $this->markPassenger($seat, ['verdict' => 'clear', 'checked_at' => now()]);
        $this->closeSeatAlert($seat, 'cleared', (string) ($payload['note'] ?? 'Resolved by field officer.'));
        $this->refreshCounts($check);
        $this->audit->record($officer, 'field.seat_resolved', 'field_check', $check->id, 'Resolved seat '.$seat->seat, 'done', [], $request);

        return [
            'message' => 'Seat '.$seat->seat.' resolved.',
            'seat' => $this->presenter->seat($seat->fresh()),
            'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function escalate(FieldCheck $check, string $passenger, array $payload, Officer $officer, Request $request): array
    {
        $seat = $this->seat($check, $passenger);
        $category = (string) $payload['category'];
        $severity = (string) ($payload['severity'] ?? 'high');
        $hospitality = $this->isHospitalityCheck($check);
        $actionTaken = (string) ($payload['actionTaken'] ?? ($hospitality ? 'held_at_front_desk' : 'vehicle_detained'));
        $reference = $this->escalationReference();
        $manifest = $check->manifest;

        $incident = $this->incidents->create([
            'title' => 'Priority alert — '.$category,
            'type' => 'field_escalation',
            'severity' => $severity,
            'summary' => $payload['note'] ?? 'Priority alert raised from the field manifest check.',
            'manifestId' => $this->emfManifestId($check),
            'watchlistEntryId' => $this->watchlistEntryId($seat),
            'location' => $this->manifestLocation($manifest, $officer),
            'dutyPointId' => $check->duty_point_id,
            'assigneeId' => $payload['assigneeId'] ?? null,
            'source' => 'field_app',
        ], $officer, $request);

        $incident->forceFill([
            'category' => $category,
            'report_state' => 'escalated',
            'signed_at' => now(),
            'signed_by' => $officer->id,
            'linked_vehicle' => $this->manifestVehicle($manifest),
            'occurred_at' => now(),
            'metadata' => array_merge($incident->metadata ?? [], [
                'fieldCheckId' => $check->id,
                'seatId' => $seat->id,
                'seat' => $seat->seat,
                'category' => $category,
                'actionTaken' => $actionTaken,
                'escalationReference' => $reference,
            ]),
        ])->save();

        $alert = $this->createSeatAlert($check, $seat, 'priority_escalation', (string) ($payload['note'] ?? ''), 'critical');
        $alert->forceFill([
            'status' => 'escalated',
            'assigned_officer_id' => $payload['assigneeId'] ?? null,
            'match_rule' => 'Field escalation',
            'metadata' => array_merge($alert->metadata ?? [], [
                'incidentId' => $incident->id,
                'category' => $category,
                'actionTaken' => $actionTaken,
                'escalationReference' => $reference,
            ]),
        ])->save();

        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => 'escalated',
            'note' => $payload['note'] ?? 'Priority alert sent to command ops room.',
            'actor_id' => $officer->id,
            'metadata' => ['category' => $category, 'actionTaken' => $actionTaken],
        ]);

        $seat->forceFill([
            'status' => 'escalated',
            'reason' => $category,
            'note' => $payload['note'] ?? null,
            'flagged_at' => $seat->flagged_at ?? now(),
            'alert_id' => $alert->id,
            'incident_id' => $incident->id,
        ])->save();

        $check->forceFill([
            'status' => 'on_hold',
            'hold_at' => now(),
            'hold_reason' => $category,
            'ops_alert_reference' => $reference,
            'incident_id' => $incident->id,
        ])->save();
        $this->refreshCounts($check);
        $this->audit->record($officer, 'field.priority_escalated', 'incident', $incident->id, 'Priority alert '.$reference.' sent to ops room', 'warning', [], $request);

        return [
            'message' => 'Priority alert sent to command ops room.',
            'escalationReference' => $reference,
            'incidentId' => $incident->id,
            'incidentNumber' => $incident->incident_number,
            'opsRoom' => $officer->ops_room ?? 'State command operations room',
            'instructions' => $hospitality ? [
                'Keep the guest at the front desk where you can see them.',
                'Do not let the guest leave the property or return to the room alone.',
                'The ops room will call you within 5 minutes.',
            ] : [
                'Keep the bus at the checkpoint.',
                'Keep seat '.$seat->seat.' in sight. Do not release or question them further.',
                'The ops room will call you within 5 minutes.',
            ],
            'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * Raise a vehicle-wide priority alert and hold the whole vehicle.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function vehicleAlert(FieldCheck $check, array $payload, Officer $officer, Request $request): array
    {
        $manifest = $check->manifest;
        $category = (string) $payload['category'];
        $severity = (string) ($payload['severity'] ?? 'critical');
        $actionTaken = (string) ($payload['actionTaken'] ?? 'vehicle_detained');
        $occurredAt = isset($payload['occurredAt']) ? Carbon::parse((string) $payload['occurredAt']) : now();
        $checkpoint = (string) ($payload['checkpoint'] ?? $this->manifestLocation($manifest, $officer));
        $reference = $this->escalationReference();
        $subjectId = match (true) {
            $manifest instanceof EmfManifest => $manifest->id,
            $manifest instanceof RoadManifest => 'road_'.$manifest->id,
            default => null,
        };

        $incident = $this->incidents->create([
            'title' => 'Vehicle priority alert — '.$category,
            'type' => 'vehicle_escalation',
            'category' => $category,
            'severity' => $severity,
            'summary' => $payload['note'] ?? 'Vehicle-wide priority alert raised from the field manifest check.',
            'manifestId' => $this->emfManifestId($check),
            'location' => $checkpoint,
            'dutyPointId' => $check->duty_point_id,
            'assigneeId' => $payload['assigneeId'] ?? null,
            'source' => 'field_app',
        ], $officer, $request);

        $incident->forceFill([
            'category' => $category,
            'report_state' => 'escalated',
            'signed_at' => now(),
            'signed_by' => $officer->id,
            'linked_vehicle' => $this->manifestVehicle($manifest),
            'occurred_at' => $occurredAt,
            'metadata' => array_merge($incident->metadata ?? [], [
                'fieldCheckId' => $check->id,
                'scope' => 'vehicle',
                'category' => $category,
                'actionTaken' => $actionTaken,
                'vehicleType' => $payload['vehicleType'] ?? $this->manifestVehicleType($manifest),
                'subjectName' => $payload['subjectName'] ?? null,
                'checkpoint' => $checkpoint,
                'occurredAt' => $occurredAt->toIso8601String(),
                'escalationReference' => $reference,
            ]),
        ])->save();

        $evidenceCount = 0;
        foreach ((array) ($payload['evidence'] ?? []) as $evidence) {
            if (! is_array($evidence) || empty($evidence['fileUrl'])) {
                continue;
            }

            IncidentAttachment::create([
                'id' => 'att_'.Str::lower((string) Str::ulid()),
                'incident_id' => $incident->id,
                'attachment_type' => $evidence['type'] ?? 'photo',
                'file_url' => $evidence['fileUrl'],
                'file_size' => $evidence['fileSize'] ?? null,
                'duration_seconds' => $evidence['durationSeconds'] ?? null,
                'uploaded_by' => $officer->id,
            ]);
            $evidenceCount++;
        }

        $alert = Alert::create([
            'id' => 'al_'.Str::lower((string) Str::ulid()),
            'alert_number' => $this->alertNumber(),
            'type' => 'critical',
            'title' => 'Vehicle priority alert — '.($this->manifestVehicle($manifest) ?? $this->manifestLabel($manifest)),
            'summary' => $payload['note'] ?? 'Vehicle-wide priority alert from the field app.',
            'subject_type' => 'vehicle',
            'subject_id' => $subjectId,
            'manifest_id' => $this->emfManifestId($check),
            'confidence' => null,
            'mode' => $this->manifestMode($manifest),
            'route' => $this->manifestRoute($manifest),
            'duty_point_id' => $check->duty_point_id,
            'state_code' => $manifest instanceof EmfManifest ? $manifest->state_code : $officer->state_code,
            'lga_id' => $manifest instanceof EmfManifest ? $manifest->lga_id : $officer->lga_id,
            'status' => 'escalated',
            'sla_seconds' => 120,
            'detected_at' => now(),
            'verified_at' => now(),
            'match_rule' => 'Field vehicle escalation',
            'metadata' => [
                'incidentId' => $incident->id,
                'fieldCheckId' => $check->id,
                'scope' => 'vehicle',
                'category' => $category,
                'actionTaken' => $actionTaken,
                'escalationReference' => $reference,
            ],
        ]);

        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => 'escalated',
            'note' => $payload['note'] ?? 'Vehicle-wide priority alert sent to command ops room.',
            'actor_id' => $officer->id,
            'metadata' => ['category' => $category, 'actionTaken' => $actionTaken, 'scope' => 'vehicle'],
        ]);

        $incident->forceFill(['alert_id' => $alert->id])->save();

        $check->forceFill([
            'status' => 'on_hold',
            'hold_at' => now(),
            'hold_reason' => $category,
            'ops_alert_reference' => $reference,
            'incident_id' => $incident->id,
        ])->save();
        $this->refreshCounts($check);

        if ($manifest instanceof EmfManifest) {
            FieldManifestEvent::create([
                'manifest_id' => $manifest->id,
                'event_type' => 'vehicle_priority_alert',
                'location' => data_get($manifest, 'dutyPoint.name') ?? data_get($officer, 'dutyPoint.name') ?? 'Checkpoint',
                'logged_at' => now(),
                'source' => 'manual',
                'note' => 'Vehicle-wide priority alert '.$reference,
                'actor_id' => $officer->id,
            ]);
        }

        $this->audit->record($officer, 'field.vehicle_priority_alert', 'incident', $incident->id, 'Vehicle priority alert '.$reference.' sent to ops room', 'warning', ['alertId' => $alert->id], $request);

        return [
            'message' => 'Vehicle-wide priority alert sent to the command ops room.',
            'scope' => 'vehicle',
            'escalationReference' => $reference,
            'alertId' => $alert->id,
            'alertNumber' => $alert->alert_number,
            'incidentId' => $incident->id,
            'incidentNumber' => $incident->incident_number,
            'occurredAt' => $occurredAt->toIso8601String(),
            'checkpoint' => $checkpoint,
            'evidenceCount' => $evidenceCount,
            'hold' => [
                'held' => true,
                'heldAt' => $check->hold_at?->toIso8601String(),
                'reason' => $category,
                'opsAlertReference' => $reference,
            ],
            'opsRoom' => $officer->ops_room ?? 'State command operations room',
            'instructions' => [
                'Keep the vehicle at the checkpoint.',
                'Do not release the vehicle until the ops room confirms.',
                'The ops room will call you within 5 minutes.',
            ],
            'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function hold(FieldCheck $check, array $payload, Officer $officer, Request $request): array
    {
        $reference = $this->reference('HLD');
        $check->forceFill([
            'status' => 'on_hold',
            'hold_at' => now(),
            'hold_reason' => $payload['reason'] ?? 'Held for ops room review.',
            'ops_alert_reference' => $reference,
        ])->save();

        $this->audit->record($officer, 'field.bus_held', 'field_check', $check->id, 'Bus held for ops room', 'warning', ['reference' => $reference], $request);

        return [
            'message' => 'Bus held. Ops room notified.',
            'holdReference' => $reference,
            'opsRoom' => $officer->ops_room ?? 'State command operations room',
            'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function acknowledgeHold(FieldCheck $check, Officer $officer, Request $request): array
    {
        $check->forceFill(['hold_acknowledged_at' => now()])->save();
        $this->audit->record($officer, 'field.hold_acknowledged', 'field_check', $check->id, 'Acknowledged ops room hold', 'done', [], $request);

        return ['message' => 'Hold acknowledged.', 'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident']))];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function release(FieldCheck $check, array $payload, Officer $officer, Request $request): array
    {
        $incident = isset($payload['incidentId']) ? Incident::query()->find($payload['incidentId']) : $check->incident;

        $check->forceFill([
            'status' => 'ops_takeover',
            'released_at' => now(),
            'completed_at' => now(),
            'incident_id' => $incident->id ?? $check->incident_id,
            'notes' => $payload['note'] ?? $check->notes,
        ])->save();

        if ($incident) {
            $incident->forceFill(['report_state' => 'under_investigation'])->save();
        }

        $this->refreshCounts($check);
        $this->audit->record($officer, 'field.ops_takeover', 'field_check', $check->id, 'Ops room took over and released the bus', 'done', [], $request);

        return [
            'message' => 'Ops room has taken over. Bus released.',
            'incidentId' => $incident?->id,
            'incidentNumber' => $incident?->incident_number,
            'check' => $this->presenter->record($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function clearVehicle(FieldCheck $check, array $payload, Officer $officer, Request $request): array
    {
        $check->loadMissing(['seats.passenger', 'manifest', 'officer']);
        $counts = $this->presenter->counts($check);
        $blocked = $counts['flagged'] + $counts['mismatch'] + $counts['unverified'] + $counts['escalated'] + $counts['pending'];

        if ($blocked > 0) {
            throw NpisApiException::make(409, 'UNRESOLVED_SEATS', 'Resolve all flagged or pending seats before clearing the vehicle.', [
                'blockedSeats' => $blocked,
            ]);
        }

        $reference = $this->clearanceReference();
        $check->forceFill([
            'status' => 'cleared',
            'vehicle_cleared' => true,
            'clearance_reference' => $reference,
            'completed_at' => now(),
            'notes' => $payload['note'] ?? $check->notes,
        ])->save();

        $manifest = $check->manifest;
        if ($manifest instanceof EmfManifest) {
            $manifest->forceFill([
                'arrival_status' => 'checked',
                'verdict' => 'clear',
                'checked_at' => now(),
                'checked_by_officer_id' => $officer->id,
                'clearance_reference' => $reference,
                'cleared_at' => now(),
                'checked_count' => $counts['present'] + $counts['clearedWithNote'],
            ])->save();

            FieldManifestEvent::create([
                'manifest_id' => $manifest->id,
                'event_type' => 'vehicle_cleared',
                'location' => data_get($check, 'dutyPoint.name') ?? 'Checkpoint',
                'logged_at' => now(),
                'source' => 'manual',
                'note' => 'Vehicle cleared with reference '.$reference,
                'actor_id' => $officer->id,
            ]);
        }

        $this->audit->record($officer, 'field.vehicle_cleared', 'field_check', $check->id, 'Vehicle cleared '.$reference, 'done', [], $request);

        return [
            'message' => 'Vehicle cleared.',
            'clearanceReference' => $reference,
            'loggedAt' => now()->toIso8601String(),
            'officer' => $officer->full_name.' ('.$officer->service_number.')',
            'counts' => $counts,
            'record' => $this->presenter->record($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident'])),
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function reveal(FieldCheck $check, string $passenger, array $fields, string $reason, Officer $officer, Request $request): array
    {
        $seat = $this->seat($check, $passenger);
        $values = $this->presenter->reveal($seat, $fields);
        $this->audit->record($officer, 'field.identity_revealed', 'manifest_passenger', $seat->manifest_passenger_id, 'Revealed '.implode(', ', $fields).' for seat '.$seat->seat, 'warning', ['reason' => $reason], $request);

        return [
            'message' => 'Identity fields revealed.',
            'fields' => $values,
            'reason' => $reason,
            'revealedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addNote(FieldCheck $check, string $note, Officer $officer, Request $request): array
    {
        $check->forceFill(['notes' => trim(($check->notes ? $check->notes."\n" : '').'['.now()->toIso8601String().'] '.$officer->full_name.': '.$note)])->save();
        $this->audit->record($officer, 'field.check_note', 'field_check', $check->id, 'Added note to check', 'done', [], $request);

        return ['message' => 'Note added.', 'check' => $this->presenter->workspace($check->fresh(['seats.passenger', 'manifest', 'officer', 'incident']))];
    }

    /**
     * @return list<array{id: string, type: string, seat: string|null, status: string, reason: string|null, identity: array<string, mixed>}>
     */
    private function passengerRows(EmfManifest|RoadManifest $manifest): array
    {
        if ($manifest instanceof RoadManifest) {
            $manifest->loadMissing('trip');
            $trip = $manifest->trip;

            $passengers = $trip
                ? TripBooking::query()
                    ->whereIn('trip_id', array_values(array_unique(array_filter([(string) $trip->id, (string) $trip->uuid]))))
                    ->with('tripBookingPassengers')
                    ->get()
                    ->flatMap(fn (TripBooking $booking) => $booking->tripBookingPassengers)
                : collect();

            return $passengers->map(fn (TripBookingPassenger $passenger): array => [
                'id' => (string) $passenger->id,
                'type' => TripBookingPassenger::class,
                'seat' => $passenger->selected_seat,
                'status' => 'pending',
                'reason' => null,
                'identity' => [
                    'name' => $passenger->name,
                    'nin' => null,
                    'dob' => null,
                    'sex' => $passenger->gender,
                    'phone' => $passenger->phone_number,
                    'photoUrl' => null,
                    'confidence' => null,
                ],
            ])->values()->all();
        }

        $manifest->loadMissing('passengers');

        return $manifest->passengers->map(function (ManifestPassenger $passenger): array {
            $status = match ($passenger->verdict) {
                'flagged' => 'flagged',
                'mismatch' => 'mismatch',
                'unverified' => 'unverified',
                default => 'pending',
            };

            return [
                'id' => $passenger->id,
                'type' => ManifestPassenger::class,
                'seat' => $passenger->seat,
                'status' => $status,
                'reason' => $status !== 'pending' ? 'flagged_at_booking' : null,
                'identity' => [
                    'name' => $passenger->full_name,
                    'nin' => $passenger->nin,
                    'dob' => $passenger->dob?->format('Y-m-d'),
                    'sex' => $passenger->sex,
                    'phone' => $passenger->phone,
                    'photoUrl' => $passenger->photo_url,
                    'confidence' => $passenger->identity_confidence,
                ],
            ];
        })->values()->all();
    }

    private function seat(FieldCheck $check, string $passenger): FieldCheckSeat
    {
        $passengerId = str_starts_with($passenger, 'pax_road_') ? substr($passenger, 9) : $passenger;

        $seat = FieldCheckSeat::query()
            ->where('field_check_id', $check->id)
            ->where('manifest_passenger_id', $passengerId)
            ->first();

        if (! $seat) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Seat is not part of this check.');
        }

        return $seat;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function markPassenger(FieldCheckSeat $seat, array $values): void
    {
        $passenger = $seat->passenger;

        if ($passenger instanceof ManifestPassenger) {
            $passenger->forceFill($values)->save();
        }
    }

    /**
     * @return array<string, int>
     */
    private function refreshCounts(FieldCheck $check): array
    {
        $seats = FieldCheckSeat::query()->where('field_check_id', $check->id)->get();
        $counts = [
            'listed' => $seats->count(),
            'present' => $seats->where('status', 'present')->count(),
            'flagged' => $seats->where('status', 'flagged')->count(),
            'mismatch' => $seats->where('status', 'mismatch')->count(),
            'unverified' => $seats->where('status', 'unverified')->count(),
            'escalated' => $seats->where('status', 'escalated')->count(),
            'clearedWithNote' => $seats->where('status', 'cleared_with_note')->count(),
            'pending' => $seats->where('status', 'pending')->count(),
        ];

        $check->forceFill([
            'listed_count' => $counts['listed'],
            'confirmed_count' => $counts['present'] + $counts['clearedWithNote'],
            'flagged_count' => $counts['flagged'],
            'unverified_count' => $counts['unverified'] + $counts['mismatch'],
            'cleared_with_note_count' => $counts['clearedWithNote'],
        ]);

        if (! in_array($check->status, ['on_hold', 'ops_takeover', 'cleared'], true)) {
            $blocked = $counts['flagged'] + $counts['mismatch'] + $counts['unverified'] + $counts['escalated'] + $counts['pending'];
            $check->status = $blocked === 0 ? 'ready' : 'in_progress';
        }

        $check->save();

        return $counts;
    }

    private function createSeatAlert(FieldCheck $check, FieldCheckSeat $seat, string $reason, string $note, string $status): Alert
    {
        $manifest = $check->manifest;
        $passenger = $seat->passenger;
        $snapshot = (array) ($seat->identity_snapshot ?? []);
        $snapshotManifest = data_get($check, 'metadata.manifest');
        $snapshotManifest = is_array($snapshotManifest) ? $snapshotManifest : [];
        $hospitality = $this->isHospitalityCheck($check);
        $type = in_array($reason, ['watchlist_hit', 'suspected_impersonation', 'priority_escalation'], true) || $status === 'critical'
            ? 'critical'
            : 'flagged';

        $alert = Alert::create([
            'id' => 'al_'.Str::lower((string) Str::ulid()),
            'alert_number' => $this->alertNumber(),
            'type' => $type,
            'title' => ($hospitality ? 'Room ' : 'Seat ').$seat->seat.' flagged — '.Str::headline($reason),
            'summary' => $note !== '' ? $note : 'Passenger flagged during field manifest check.',
            'subject_type' => 'passenger',
            'subject_id' => $seat->manifest_passenger_id,
            'manifest_id' => $this->emfManifestId($check),
            'watchlist_entry_id' => $this->watchlistEntryId($seat),
            'confidence' => $passenger instanceof ManifestPassenger ? $passenger->identity_confidence : ($snapshot['confidence'] ?? null),
            'mode' => $this->manifestMode($manifest) ?? ($snapshotManifest['mode'] ?? ($hospitality ? 'hospitality' : null)),
            'route' => $this->manifestRoute($manifest) ?? data_get($snapshotManifest, 'property.address') ?? data_get($snapshotManifest, 'route.origin'),
            'duty_point_id' => $check->duty_point_id,
            'state_code' => $manifest instanceof EmfManifest ? $manifest->state_code : $check->officer?->state_code,
            'lga_id' => $manifest instanceof EmfManifest ? $manifest->lga_id : $check->officer?->lga_id,
            'status' => 'open',
            'sla_seconds' => 120,
            'detected_at' => now(),
            'verified_at' => now(),
            'match_rule' => in_array($reason, ['watchlist_hit', 'priority_escalation'], true) ? 'Exact NIN + name · High risk' : Str::headline($reason),
            'boarding_point' => $passenger instanceof ManifestPassenger ? $passenger->boarding_point : null,
            'metadata' => [
                'fieldCheckId' => $check->id,
                'seatId' => $seat->id,
                'seat' => $seat->seat,
                'room' => $seat->seat,
                'flagReason' => $reason,
            ],
        ]);

        AlertAction::create([
            'alert_id' => $alert->id,
            'action' => 'flagged',
            'note' => $note !== '' ? $note : 'Seat flagged during field check.',
            'actor_id' => $check->officer_id,
            'metadata' => ['reason' => $reason],
        ]);

        return $alert;
    }

    private function closeSeatAlert(FieldCheckSeat $seat, string $outcome, string $note): void
    {
        if (! $seat->alert_id) {
            return;
        }

        Alert::query()->where('id', $seat->alert_id)->update([
            'status' => 'closed',
            'field_outcome' => $outcome,
            'resolution' => $note,
            'updated_at' => now(),
        ]);
    }

    private function emfManifestId(FieldCheck $check): ?string
    {
        return $check->manifest instanceof EmfManifest ? $check->manifest->id : null;
    }

    private function watchlistEntryId(FieldCheckSeat $seat): ?string
    {
        $passenger = $seat->passenger;

        return $passenger instanceof ManifestPassenger ? $passenger->watchlist_entry_id : null;
    }

    private function manifestLabel(EmfManifest|RoadManifest|null $manifest): string
    {
        if ($manifest instanceof EmfManifest) {
            return $manifest->manifest_number;
        }

        if ($manifest instanceof RoadManifest) {
            $manifest->loadMissing('trip');

            return (string) (data_get($manifest, 'trip.uuid') ?? 'road manifest');
        }

        return 'manifest';
    }

    private function manifestMode(EmfManifest|RoadManifest|null $manifest): ?string
    {
        return match (true) {
            $manifest instanceof EmfManifest => $manifest->mode,
            $manifest instanceof RoadManifest => 'road',
            default => null,
        };
    }

    private function isHospitalityCheck(FieldCheck $check): bool
    {
        if ($check->manifest instanceof EmfManifest && $check->manifest->mode === 'hospitality') {
            return true;
        }

        if (data_get($check, 'metadata.manifest.mode') === 'hospitality') {
            return true;
        }

        return str_starts_with((string) $check->manifest_id, 'htl_');
    }

    private function manifestRoute(EmfManifest|RoadManifest|null $manifest): ?string
    {
        if ($manifest instanceof EmfManifest) {
            return $manifest->route_origin.' → '.$manifest->route_destination;
        }

        if ($manifest instanceof RoadManifest) {
            $manifest->loadMissing(['trip.departureRegion', 'trip.destinationRegion']);
            $trip = $manifest->trip;

            if (! $trip) {
                return null;
            }

            $origin = $trip->from ?? $trip->departureRegion?->name;
            $destination = $trip->to ?? $trip->destinationRegion?->name;

            return trim(($origin ?? '').' → '.($destination ?? ''), ' →') ?: null;
        }

        return null;
    }

    private function manifestVehicle(EmfManifest|RoadManifest|null $manifest): ?string
    {
        if ($manifest instanceof EmfManifest) {
            return $manifest->vehicle_registration;
        }

        if ($manifest instanceof RoadManifest) {
            $manifest->loadMissing('trip.vehicle');

            return $manifest->trip?->vehicle?->plate_no;
        }

        return null;
    }

    private function manifestVehicleType(EmfManifest|RoadManifest|null $manifest): ?string
    {
        if ($manifest instanceof EmfManifest) {
            return $manifest->vehicle_type;
        }

        if ($manifest instanceof RoadManifest) {
            $manifest->loadMissing('trip.vehicle');
            $vehicle = $manifest->trip?->vehicle;
            $value = data_get($vehicle, 'name') ?? data_get($vehicle, 'type');

            return is_string($value) ? $value : null;
        }

        return null;
    }

    private function manifestLocation(EmfManifest|RoadManifest|null $manifest, Officer $officer): string
    {
        $location = ($manifest instanceof EmfManifest ? $manifest->dutyPoint?->name : null)
            ?? data_get($officer, 'dutyPoint.name')
            ?? 'Checkpoint';

        return (string) $location;
    }

    private function reference(string $prefix): string
    {
        do {
            $reference = $prefix.'-'.now()->format('md').'-'.Str::upper(Str::random(4));
        } while (FieldCheck::query()->where('check_reference', $reference)->orWhere('ops_alert_reference', $reference)->exists());

        return $reference;
    }

    private function escalationReference(): string
    {
        do {
            $reference = 'ESC-'.now()->format('Y').'-'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        } while (FieldCheck::query()->where('ops_alert_reference', $reference)->exists());

        return $reference;
    }

    private function clearanceReference(): string
    {
        do {
            $reference = 'CLR-'.now()->format('md').'-'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        } while (FieldCheck::query()->where('clearance_reference', $reference)->exists());

        return $reference;
    }

    private function alertNumber(): string
    {
        do {
            $number = 'AL-'.now()->format('y').'-'.str_pad((string) (Alert::query()->count() + 1), 5, '0', STR_PAD_LEFT);
        } while (Alert::query()->where('alert_number', $number)->exists());

        return $number;
    }
}
