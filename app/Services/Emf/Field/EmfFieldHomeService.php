<?php

namespace App\Services\Emf\Field;

use App\Models\Emf\Alert;
use App\Models\Emf\AlertAction;
use App\Models\Emf\FieldCheck;
use App\Models\Emf\Incident;
use App\Models\Emf\Manifest;
use App\Models\Emf\Notification;
use App\Models\Emf\Officer;
use App\Models\Manifest as RoadManifest;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class EmfFieldHomeService
{
    public function __construct(
        private readonly EmfFieldPresenter $presenter,
        private readonly EmfFieldHotelService $hotels,
        private readonly EmfFieldHotelManifestClient $hotelManifests,
        private readonly EmfFieldManifestResolver $manifests,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function home(Officer $officer): array
    {
        $officer->loadMissing(['dutyPoint', 'state', 'lga']);
        $point = $officer->dutyPoint;
        $dutyPointName = $point?->name;
        $shiftEnd = $point ? $this->shiftEnd($point->shift_end) : null;
        $activeAlerts = $this->alertsQuery($officer);

        return [
            'officer' => [
                'officerId' => $officer->id,
                'fullName' => $officer->full_name,
                'rank' => $officer->rank,
                'serviceNumber' => $officer->service_number,
                'photoUrl' => $officer->photo_url,
                'status' => $officer->status,
                'stateCommand' => $officer->state?->name,
            ],
            'duty' => [
                'dutyPoint' => $point?->name,
                'dutyPointId' => $point?->id,
                'lga' => $officer->lga?->name,
                'state' => $officer->state?->name,
                'shiftStart' => $point?->shift_start,
                'shiftEnd' => $point?->shift_end,
                'shiftEndsAt' => $shiftEnd?->toIso8601String(),
                'shiftRemainingSeconds' => $shiftEnd instanceof Carbon ? max(0, (int) now()->diffInSeconds($shiftEnd, false)) : null,
            ],
            'quickActions' => [
                ['key' => 'report_incident', 'label' => 'Report incident', 'subtitle' => 'Problem at your post'],
                ['key' => 'call_ops_room', 'label' => 'Call ops room', 'subtitle' => $officer->ops_room ?? 'State command operations room', 'phone' => $officer->ops_room ?? config('emf.field.ops_room_phone')],
            ],
            'opsRoom' => [
                'name' => $dutyPointName ?? 'State command operations room',
                'phone' => $officer->ops_room ?? config('emf.field.ops_room_phone'),
            ],
            'alerts' => [
                'active' => (clone $activeAlerts)->whereIn('status', ['open', 'acknowledged', 'assigned', 'escalated'])->count(),
                'resolved' => (clone $activeAlerts)->whereIn('status', ['dismissed', 'closed'])->count(),
                'unreadNotifications' => Notification::query()->where('officer_id', $officer->id)->where('status', 'unread')->count(),
            ],
            'upcomingManifests' => $this->upcomingQuery($officer)->limit(4)->get()
                ->map(fn (Manifest $manifest): array => [
                    ...$this->presenter->manifest($manifest),
                    'canStartCheck' => in_array($manifest->arrival_status, ['arrived', 'in_transit'], true) || $manifest->departed_at !== null,
                ])->values()->all(),
            'myHotels' => array_slice($this->hotels->hotels($officer)['data'], 0, 5),
            'recentlyChecked' => $this->recentChecks($officer, 4),
            'recentActivity' => $this->recentActivity($officer),
            'serverTime' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{found: bool, query: string, message: string, manifest?: array<string, mixed>, latestCheck?: array<string, mixed>|null, messages?: array<string, string>}
     */
    public function search(string $query, Officer $officer, string $type): array
    {
        $query = trim($query);

        if ($type === 'hotel') {
            return $this->searchHotel($query, $officer);
        }

        return $this->searchTransport($query);
    }

    /**
     * @return array{found: bool, query: string, message: string, manifest?: array<string, mixed>, latestCheck?: array<string, mixed>|null, messages?: array<string, string>}
     */
    private function searchTransport(string $query): array
    {
        $normalized = Str::upper(preg_replace('/[^A-Za-z0-9]/', '', $query) ?? '');

        $manifest = RoadManifest::query()
            ->with([
                'trip.vehicle.user',
                'trip.departureRegion',
                'trip.destinationRegion',
                'trip.transitCompany',
                'trip.tripBookings.tripBookingPassengers',
            ])
            ->whereHas('trip.vehicle', fn (Builder $builder) => $builder->whereRaw(
                "REPLACE(REPLACE(UPPER(plate_no), ' ', ''), '-', '') = ?",
                [$normalized],
            ))
            ->latest('id')
            ->first();

        if (! $manifest) {
            return $this->notFound($query, 'transport');
        }

        return [
            'found' => true,
            'query' => $query,
            'message' => 'Manifest found.',
            'manifest' => $this->presenter->manifest($manifest, true, true),
            'latestCheck' => null,
        ];
    }

    /**
     * @return array{found: bool, query: string, message: string, manifest?: array<string, mixed>, latestCheck?: array<string, mixed>|null, messages?: array<string, string>}
     */
    private function searchHotel(string $query, Officer $officer): array
    {
        $hotelManifest = $this->hotelManifests->find($query, $officer);

        if ($hotelManifest !== null) {
            return [
                'found' => true,
                'query' => $query,
                'message' => 'Manifest found.',
                'manifest' => $this->hotels->externalManifest($hotelManifest),
                'latestCheck' => null,
            ];
        }

        return $this->notFound($query, 'hotel');
    }

    /**
     * @return array{found: bool, query: string, message: string, messages: array<string, string>}
     */
    private function notFound(string $query, string $type): array
    {
        $roadMessage = 'No NTEM manifest matches this plate today. No commercial bus carrying passengers without one is an offence.';
        $hotelMessage = 'No NTEM guest manifest matches this ID tonight. Check the ID with the front desk, or report the hotel if it has guests but no manifest.';

        return [
            'found' => false,
            'query' => $query,
            'message' => $type === 'hotel' ? $hotelMessage : $roadMessage,
            'messages' => [
                'road' => $roadMessage,
                'hospitality' => $hotelMessage,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function upcoming(Officer $officer, ?string $manifestId = null): array
    {
        if ($manifestId !== null) {
            $manifest = $this->manifests->resolve($manifestId);

            if (! $manifest) {
                return ['manifest' => null];
            }

            if ($manifest instanceof RoadManifest) {
                return [
                    'manifest' => [
                        ...$this->presenter->manifest($manifest, true),
                        'canStartCheck' => true,
                    ],
                ];
            }

            return [
                'manifest' => [
                    ...$this->presenter->manifest($manifest, true),
                    'canStartCheck' => in_array($manifest->arrival_status, ['arrived', 'in_transit'], true) || $manifest->departed_at !== null,
                ],
            ];
        }

        return [
            'data' => $this->upcomingQuery($officer)->limit(20)->get()
                ->map(fn (Manifest $manifest): array => [
                    ...$this->presenter->manifest($manifest, true),
                    'canStartCheck' => in_array($manifest->arrival_status, ['arrived', 'in_transit'], true) || $manifest->departed_at !== null,
                ])->values()->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentChecks(Officer $officer, int $limit = 10): array
    {
        return FieldCheck::query()
            ->where('officer_id', $officer->id)
            ->with(['manifest', 'officer', 'seats', 'incident'])
            ->latest('started_at')
            ->limit($limit)
            ->get()
            ->map(fn (FieldCheck $check): array => $this->presenter->check($check))
            ->values()
            ->all();
    }

    /**
     * A merged, newest-first feed of the officer's recent field activity.
     *
     * @return list<array<string, mixed>>
     */
    public function recentActivity(Officer $officer, int $limit = 6): array
    {
        $activities = [];

        $checks = FieldCheck::query()
            ->where('officer_id', $officer->id)
            ->with('manifest')
            ->latest('started_at')
            ->limit($limit)
            ->get();

        foreach ($checks as $check) {
            [$operator, $number, $nouns] = $this->checkLabels($check);

            $activities[] = $this->activity(
                'assignment', 'New assignment', 'Verify '.$nouns.' records · '.$operator,
                $check->started_at, 'done', 'check', $check->id,
            );

            if ($check->completed_at !== null) {
                $activities[] = $this->activity(
                    'verification', 'Verification submitted', $number === null ? $operator : $operator.' · '.$number,
                    $check->completed_at, 'done', 'check', $check->id,
                );
            }
        }

        $alerts = $this->alertsQuery($officer)
            ->with('actions')
            ->latest('updated_at')
            ->limit($limit)
            ->get();

        foreach ($alerts as $alert) {
            $updatedByCommand = $alert->actions->contains(
                static fn (AlertAction $action): bool => $action->actor_id !== null && $action->actor_id !== $officer->id
            );

            $activities[] = $this->activity(
                'alert', $updatedByCommand ? 'Alert updated by Command' : 'Alert updated', $this->alertSubtitle($alert),
                $alert->updated_at, 'warning', 'alert', $alert->id,
            );
        }

        $reports = Incident::query()
            ->where('reported_by', $officer->id)
            ->latest('reported_at')
            ->limit($limit)
            ->get();

        foreach ($reports as $report) {
            $activities[] = $this->activity(
                'report', 'Incident report submitted', $report->incident_number.' · sent to Ops room',
                $report->reported_at, 'done', 'report', $report->id,
            );
        }

        return collect($activities)
            ->sortByDesc('_at')
            ->take($limit)
            ->map(function (array $activity): array {
                unset($activity['_at']);

                return $activity;
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function activity(string $type, string $title, string $subtitle, Carbon $at, string $status, string $targetType, string $targetId): array
    {
        return [
            'activityId' => 'act_'.$type.'_'.$targetId,
            'type' => $type,
            'icon' => $type,
            'title' => $title,
            'subtitle' => $subtitle,
            'time' => $at->format('H:i'),
            'occurredAt' => $at->toIso8601String(),
            'status' => $status,
            'targetType' => $targetType,
            'targetId' => $targetId,
            '_at' => $at,
        ];
    }

    /**
     * @return array{0: string, 1: string|null, 2: string}
     */
    private function checkLabels(FieldCheck $check): array
    {
        $snapshot = $check->metadata['manifest'] ?? null;
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $manifest = $check->manifest instanceof Manifest ? $check->manifest : null;
        $manifestOperator = $manifest === null ? null : $manifest->operator;
        $manifestNumber = $manifest === null ? null : $manifest->manifest_number;
        $manifestMode = $manifest === null ? null : $manifest->mode;

        $operator = $snapshot['operator'] ?? $snapshot['hotelName'] ?? $manifestOperator ?? 'Manifest';
        $number = $snapshot['manifestNumber'] ?? $manifestNumber;
        $mode = $snapshot['mode'] ?? $manifestMode;
        $nouns = $mode === 'hospitality' ? 'guest' : 'passenger';

        return [(string) $operator, $number === null ? null : (string) $number, $nouns];
    }

    private function alertSubtitle(Alert $alert): string
    {
        $metadata = (array) ($alert->metadata ?? []);
        $place = $metadata['room'] ?? $metadata['seat'] ?? null;
        $label = $place === null
            ? $alert->alert_number
            : ($alert->mode === 'hospitality' ? 'Room ' : 'Seat ').(string) $place;
        $reason = $metadata['flagReason'] ?? null;

        return $reason === null
            ? $label.' · '.$alert->status
            : $label.' '.Str::lower(Str::headline((string) $reason)).' · '.$alert->status;
    }

    /**
     * @return Builder<Manifest>
     */
    private function upcomingQuery(Officer $officer): Builder
    {
        return Manifest::query()
            ->where('state_code', $officer->state_code)
            ->when($officer->duty_point_id, fn (Builder $query, string $point) => $query->where('duty_point_id', $point))
            ->whereNull('checked_at')
            ->whereIn('arrival_status', ['scheduled', 'in_transit', 'arrived'])
            ->whereDoesntHave('fieldChecks', fn (Builder $query) => $query->whereIn('status', ['in_progress', 'ready', 'on_hold']))
            ->with(['dutyPoint', 'passengers', 'trackingEvents'])
            ->orderBy('expected_arrival_at');
    }

    /**
     * @return Builder<Alert>
     */
    private function alertsQuery(Officer $officer): Builder
    {
        return Alert::query()
            ->where('state_code', $officer->state_code)
            ->when($officer->duty_point_id, fn (Builder $query, string $point) => $query->where('duty_point_id', $point));
    }

    private function shiftEnd(string $shiftEnd): Carbon
    {
        $end = Carbon::parse(now()->toDateString().' '.$shiftEnd);

        if ($end->isPast()) {
            $end->addDay();
        }

        return $end;
    }
}
