<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Alert;
use App\Models\Emf\DutyPoint;
use App\Models\Emf\DutyPointFacility;
use App\Models\Emf\DutyRoster;
use App\Models\Emf\DutyRosterMember;
use App\Models\Emf\Lga;
use App\Models\Emf\Officer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class EmfDutyPointService
{
    private const TYPE_MODES = [
        'motor_park' => 'road',
        'jetty' => 'sea',
        'airport' => 'air',
        'rail' => 'rail',
        'hotel' => 'hospitality',
        'other' => 'road',
    ];

    private const MODE_TYPES = [
        'road' => ['motor_park', 'other'],
        'sea' => ['jetty'],
        'air' => ['airport'],
        'rail' => ['rail'],
        'hospitality' => ['hotel'],
    ];

    private const LOCATION_LABELS = [
        'motor_park' => 'Motor park',
        'jetty' => 'Seaport',
        'airport' => 'Airport terminal',
        'rail' => 'Rail station',
        'hotel' => 'Hotel cluster',
        'other' => 'Checkpoint',
    ];

    private const SHIFTS = [
        'morning' => ['start' => '06:00', 'end' => '14:00', 'label' => 'Morning Watch'],
        'day' => ['start' => '06:00', 'end' => '18:00', 'label' => 'Day Watch'],
        'afternoon' => ['start' => '12:00', 'end' => '20:00', 'label' => 'Afternoon Watch'],
        'night' => ['start' => '18:00', 'end' => '06:00', 'label' => 'Night Watch'],
    ];

    public function __construct(private readonly EmfAuditService $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function directory(array $filters, Officer $viewer): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));
        $stateCode = (string) ($filters['stateCode'] ?? $viewer->state_code);

        $base = DutyPoint::query()->where('state_code', $stateCode);
        $query = (clone $base)
            ->when($filters['search'] ?? null, function (Builder $q, string $search): void {
                $like = '%'.$search.'%';
                $q->where(fn (Builder $inner) => $inner->where('name', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhere('address', 'like', $like)
                    ->orWhere('division', 'like', $like)
                    ->orWhereHas('facilities', fn (Builder $facility) => $facility->where('name', 'like', $like)));
            })
            ->when($filters['lgaId'] ?? null, fn (Builder $q, string $lga) => $q->where('lga_id', $lga))
            ->when($filters['division'] ?? null, fn (Builder $q, string $division) => $q->where('division', $division))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['mode'] ?? null, fn (Builder $q, string $mode) => $q->whereIn('type', self::MODE_TYPES[$mode] ?? []))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type));

        $sort = (string) ($filters['sort'] ?? 'name');
        $query->orderBy($sort === 'updated' ? 'updated_at' : 'name', $sort === 'updated' ? 'desc' : 'asc');

        $total = (clone $query)->count();
        $items = $query->with(['lga', 'state', 'facilities'])->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (DutyPoint $point): array => $this->row($point))->all();

        return [
            'data' => $items,
            'stats' => $this->modeStats($stateCode),
            'filters' => [
                'modes' => [
                    ['key' => 'road', 'label' => 'Road'],
                    ['key' => 'sea', 'label' => 'Sea'],
                    ['key' => 'air', 'label' => 'Air'],
                    ['key' => 'rail', 'label' => 'Rail'],
                    ['key' => 'hospitality', 'label' => 'Hospitality'],
                ],
                'types' => collect(self::LOCATION_LABELS)->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values()->all(),
                'lgas' => Lga::query()->where('state_code', $stateCode)->orderBy('name')->get(['id', 'name'])->toArray(),
                'divisions' => (clone $base)->whereNotNull('division')->distinct()->orderBy('division')->pluck('division')->all(),
                'statuses' => [
                    ['key' => 'active', 'label' => 'Active'],
                    ['key' => 'inactive', 'label' => 'Inactive'],
                ],
            ],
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
    public function show(DutyPoint $point): array
    {
        $point->loadMissing(['lga', 'state', 'facilities', 'roster.members.officer', 'roster.officer']);

        return [
            'dutyPoint' => $this->row($point),
            'location' => [
                'locationType' => $point->type,
                'locationLabel' => self::LOCATION_LABELS[$point->type] ?? Str::headline($point->type),
                'locationDetail' => $point->location_detail,
                'address' => $point->address,
                'landmark' => $point->landmark,
                'latitude' => $point->latitude !== null ? (float) $point->latitude : null,
                'longitude' => $point->longitude !== null ? (float) $point->longitude : null,
            ],
            'facilities' => $point->facilities->map(fn (DutyPointFacility $facility): array => $this->facilityContract($facility))->values()->all(),
            'shift' => [
                'start' => $point->shift_start,
                'end' => $point->shift_end,
                'label' => $point->shift_start.' - '.$point->shift_end,
            ],
            'rosterSummary' => $point->roster->take(14)->map(fn (DutyRoster $roster): array => $this->slot($roster))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(DutyPoint $point, Officer $viewer): array
    {
        $point->loadMissing(['lga', 'state', 'facilities', 'roster.members.officer', 'roster.officer']);
        $today = now()->toDateString();
        $todayRoster = $point->roster->filter(fn (DutyRoster $roster): bool => $roster->roster_date->format('Y-m-d') === $today);
        $onDuty = Officer::query()->where('duty_point_id', $point->id)->where('status', 'on_duty')->orderBy('full_name')->get();
        $leadCandidate = data_get($todayRoster->first(), 'officer') ?? $onDuty->first();
        $leadOfficer = $leadCandidate instanceof Officer ? $this->officerRow($leadCandidate) : null;
        $shiftEnd = Carbon::parse($today.' '.$point->shift_end);
        if ($shiftEnd->isPast()) {
            $shiftEnd->addDay();
        }

        return [
            'dutyPointId' => $point->id,
            'reference' => $point->reference,
            'name' => $point->name,
            'type' => $point->type,
            'mode' => self::TYPE_MODES[$point->type] ?? 'road',
            'facilities' => $point->facilities->map(fn (DutyPointFacility $facility): array => $this->facilityContract($facility))->values()->all(),
            'status' => $point->status,
            'stateCode' => $point->state_code,
            'stateName' => $point->state?->name,
            'lgaName' => $point->lga?->name,
            'division' => $point->division,
            'address' => $point->address,
            'landmark' => $point->landmark,
            'latitude' => $point->latitude !== null ? (float) $point->latitude : null,
            'longitude' => $point->longitude !== null ? (float) $point->longitude : null,
            'shift' => [
                'start' => $point->shift_start,
                'end' => $point->shift_end,
                'label' => $point->shift_start.' - '.$point->shift_end,
                'endsAt' => $shiftEnd->toIso8601String(),
                'remainingSeconds' => max(0, (int) now()->diffInSeconds($shiftEnd, false)),
                'isActive' => $point->status === 'active',
            ],
            'rosterToday' => $todayRoster->map(fn (DutyRoster $roster): array => $this->slot($roster))->values()->all(),
            'leadOfficer' => $leadOfficer,
            'onDutyNow' => $onDuty->map(fn (Officer $officer): array => $this->officerRow($officer))->values()->all(),
            'activeAlerts' => Alert::query()
                ->where('duty_point_id', $point->id)
                ->whereIn('status', (array) config('emf.console.alert_active_statuses', []))
                ->count(),
            'counts' => [
                'officers' => $point->officers_count,
                'grants' => $point->grants_count,
                'facilities' => $point->facilities->count(),
            ],
            'viewerCanViewOfficers' => $viewer->hasPermission('officers:read'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function create(array $payload, Officer $actor, Request $request): array
    {
        $point = DutyPoint::create([
            'id' => 'dp_'.Str::lower((string) Str::ulid()),
            'reference' => $payload['reference'] ?? $this->nextReference((string) ($payload['stateCode'] ?? $actor->state_code)),
            'state_code' => $payload['stateCode'] ?? $actor->state_code,
            'lga_id' => $payload['lgaId'] ?? null,
            'name' => $payload['name'],
            'type' => $payload['type'],
            'division' => $payload['division'] ?? null,
            'landmark' => $payload['landmark'] ?? null,
            'location_detail' => $payload['locationDetail'] ?? null,
            'address' => $payload['address'] ?? null,
            'latitude' => $payload['latitude'] ?? null,
            'longitude' => $payload['longitude'] ?? null,
            'shift_start' => $payload['shiftStart'] ?? '06:00',
            'shift_end' => $payload['shiftEnd'] ?? '18:00',
            'officers_count' => 0,
            'grants_count' => 0,
            'status' => $payload['status'] ?? 'active',
        ]);

        foreach ((array) ($payload['facilities'] ?? []) as $facility) {
            $this->createFacility($point, (array) $facility);
        }

        $this->audit->record($actor, 'duty_point.created', 'duty_point', $point->id, 'Created duty point '.$point->name, 'done', [], $request);

        return $this->show($point->fresh());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function update(DutyPoint $point, array $payload, Officer $actor, Request $request): array
    {
        $point->forceFill(array_filter([
            'lga_id' => array_key_exists('lgaId', $payload) ? $payload['lgaId'] : $point->lga_id,
            'name' => $payload['name'] ?? $point->name,
            'type' => $payload['type'] ?? $point->type,
            'division' => array_key_exists('division', $payload) ? $payload['division'] : $point->division,
            'landmark' => array_key_exists('landmark', $payload) ? $payload['landmark'] : $point->landmark,
            'location_detail' => array_key_exists('locationDetail', $payload) ? $payload['locationDetail'] : $point->location_detail,
            'address' => array_key_exists('address', $payload) ? $payload['address'] : $point->address,
            'latitude' => array_key_exists('latitude', $payload) ? $payload['latitude'] : $point->latitude,
            'longitude' => array_key_exists('longitude', $payload) ? $payload['longitude'] : $point->longitude,
            'shift_start' => $payload['shiftStart'] ?? $point->shift_start,
            'shift_end' => $payload['shiftEnd'] ?? $point->shift_end,
            'status' => $payload['status'] ?? $point->status,
        ], static fn ($value): bool => $value !== null))->save();

        if (array_key_exists('facilities', $payload)) {
            $point->facilities()->delete();
            foreach ((array) $payload['facilities'] as $facility) {
                $this->createFacility($point, (array) $facility);
            }
        }

        $this->audit->record($actor, 'duty_point.updated', 'duty_point', $point->id, 'Updated duty point '.$point->name, 'done', [], $request);

        return $this->show($point->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function setStatus(DutyPoint $point, string $status, Officer $actor, ?string $reason, Request $request): array
    {
        $point->forceFill(['status' => $status])->save();
        $this->audit->record($actor, 'duty_point.'.$status, 'duty_point', $point->id, ucfirst($status).' duty point '.$point->name, 'warning', ['reason' => $reason], $request);

        return $this->show($point->fresh());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createFacility(DutyPoint $point, array $payload): DutyPointFacility
    {
        if (empty($payload['name'])) {
            throw NpisApiException::validation('Facility name is required.', ['facilities' => 'Each facility needs a name']);
        }

        return DutyPointFacility::create([
            'id' => 'fac_'.Str::lower((string) Str::ulid()),
            'duty_point_id' => $point->id,
            'name' => (string) $payload['name'],
            'address' => $payload['address'] ?? null,
            'latitude' => $payload['latitude'] ?? null,
            'longitude' => $payload['longitude'] ?? null,
            'status' => $payload['status'] ?? 'active',
            'metadata' => $payload['metadata'] ?? [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function roster(array $filters, Officer $viewer): array
    {
        $weekStart = Carbon::parse((string) ($filters['weekStart'] ?? now()->startOfWeek()->toDateString()))->startOfDay();
        $weekEnd = $weekStart->copy()->addDays(6);
        $stateCode = (string) ($filters['stateCode'] ?? $viewer->state_code);

        $base = DutyPoint::query()->where('state_code', $stateCode);
        $query = (clone $base)
            ->when($filters['mode'] ?? null, fn (Builder $q, string $mode) => $q->whereIn('type', self::MODE_TYPES[$mode] ?? []))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($filters['dutyPointId'] ?? null, fn (Builder $q, string $id) => $q->where('id', $id))
            ->with([
                'lga',
                'state',
                'facilities',
                'roster' => fn ($q) => $q->whereBetween('roster_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                    ->with(['members.officer', 'officer'])
                    ->orderBy('roster_date')
                    ->orderBy('shift'),
            ])
            ->orderBy('name');

        $points = $query->get();

        return [
            'weekStart' => $weekStart->toDateString(),
            'weekEnd' => $weekEnd->toDateString(),
            'days' => collect(range(0, 6))->map(fn (int $offset): array => [
                'date' => $weekStart->copy()->addDays($offset)->toDateString(),
                'label' => $weekStart->copy()->addDays($offset)->format('D, j M'),
            ])->all(),
            'modeCounts' => $this->modeStats($stateCode),
            'shifts' => collect(self::SHIFTS)->map(fn (array $shift, string $key): array => ['key' => $key, ...$shift])->values()->all(),
            'dutyPoints' => $points->map(fn (DutyPoint $point): array => [
                'dutyPointId' => $point->id,
                'reference' => $point->reference,
                'name' => $point->name,
                'mode' => self::TYPE_MODES[$point->type] ?? 'road',
                'type' => $point->type,
                'locationLabel' => self::LOCATION_LABELS[$point->type] ?? Str::headline($point->type),
                'lgaName' => $point->lga?->name,
                'division' => $point->division,
                'shift' => $point->shift_start.' - '.$point->shift_end,
                'slots' => $point->roster->map(fn (DutyRoster $roster): array => $this->slot($roster))->values()->all(),
            ])->values()->all(),
            'availableOfficers' => Officer::query()
                ->where('state_code', $stateCode)
                ->whereIn('status', ['on_duty', 'off_duty'])
                ->with('dutyPoint')
                ->orderBy('full_name')
                ->limit(250)
                ->get()->map(fn (Officer $officer): array => $this->officerRow($officer))->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function assign(array $payload, Officer $actor, Request $request): array
    {
        $point = DutyPoint::query()->find($payload['dutyPointId'] ?? null);

        if (! $point) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'Duty point not found.');
        }

        $date = Carbon::parse((string) $payload['date'])->startOfDay();
        $shift = $this->shiftKey((string) ($payload['shift'] ?? $payload['shiftRotation'] ?? 'day'));
        $supervisorId = $payload['supervisorId'] ?? $payload['officerId'] ?? null;
        $officerIds = array_values(array_unique(array_filter((array) ($payload['officerIds'] ?? []), 'is_string')));

        if ($supervisorId === null && $officerIds === []) {
            throw NpisApiException::validation('Choose a supervisor or at least one officer.', ['officerIds' => 'Required']);
        }

        if ($supervisorId !== null) {
            $officerIds = array_values(array_unique(array_merge([$supervisorId], $officerIds)));
        }

        $officers = Officer::query()->whereIn('id', $officerIds)->get()->keyBy('id');

        if ($officers->count() !== count($officerIds)) {
            throw NpisApiException::validation('One or more officers were not found.', ['officerIds' => 'Invalid officer']);
        }

        $repeatWeeks = ! empty($payload['repeatWeekly']) ? max(1, min(12, (int) ($payload['repeatWeeks'] ?? 4))) : 1;
        $created = [];

        for ($week = 0; $week < $repeatWeeks; $week++) {
            $slotDate = $date->copy()->addWeeks($week);
            $roster = DutyRoster::query()->firstOrNew([
                'duty_point_id' => $point->id,
                'roster_date' => $slotDate->toDateString(),
                'shift' => $shift,
            ]);

            $roster->fill([
                'id' => $roster->id ?? 'ros_'.Str::lower((string) Str::ulid()),
                'officer_id' => $supervisorId,
                'status' => $supervisorId ? 'assigned' : 'needs_supervisor',
                'published' => false,
                'notes' => $payload['notes'] ?? null,
                'assignment_type' => $payload['assignmentType'] ?? (count($officerIds) > 1 ? 'team' : 'individual'),
                'shift_label' => $payload['shiftLabel'] ?? (self::SHIFTS[$shift]['label'] ?? Str::headline($shift)),
                'regular_shift' => (bool) ($payload['regularShift'] ?? $payload['repeatWeekly'] ?? false),
                'metadata' => [
                    'supervisorId' => $supervisorId,
                    'officerIds' => $officerIds,
                    'shiftStart' => self::SHIFTS[$shift]['start'] ?? null,
                    'shiftEnd' => self::SHIFTS[$shift]['end'] ?? null,
                    'repeatWeekly' => $repeatWeeks > 1,
                ],
                'created_by' => $actor->id,
            ])->save();

            $this->syncMembers($roster, $supervisorId, $officerIds, $payload['notes'] ?? null);
            $created[] = $roster->fresh(['dutyPoint', 'officer', 'members.officer']);
        }

        $this->audit->record($actor, 'roster.assigned', 'duty_roster', $created[0]->id, 'Assigned roster for '.$point->name.' on '.$date->toDateString(), 'done', ['assignments' => count($created)], $request);

        return [
            ...$this->slot($created[0]),
            'assignmentCount' => count($created),
            'assignments' => collect($created)->map(fn (DutyRoster $roster): array => $this->slot($roster))->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateAssignment(DutyRoster $roster, array $payload, Officer $actor, Request $request): array
    {
        $supervisorId = $payload['supervisorId'] ?? $roster->officer_id;
        $officerIds = array_key_exists('officerIds', $payload)
            ? array_values(array_unique(array_filter((array) $payload['officerIds'], 'is_string')))
            : $roster->members->pluck('officer_id')->all();

        if ($supervisorId !== null && ! in_array($supervisorId, $officerIds, true)) {
            $officerIds[] = $supervisorId;
        }

        $roster->forceFill([
            'officer_id' => $supervisorId,
            'notes' => array_key_exists('notes', $payload) ? $payload['notes'] : $roster->notes,
            'assignment_type' => $payload['assignmentType'] ?? $roster->assignment_type,
            'regular_shift' => $payload['regularShift'] ?? $roster->regular_shift,
            'status' => $supervisorId ? 'assigned' : 'needs_supervisor',
            'metadata' => array_merge($roster->metadata ?? [], [
                'supervisorId' => $supervisorId,
                'officerIds' => $officerIds,
            ]),
        ])->save();

        $this->syncMembers($roster, $supervisorId, $officerIds, $roster->notes);
        $this->audit->record($actor, 'roster.updated', 'duty_roster', $roster->id, 'Updated assignment for '.$roster->dutyPoint?->name, 'done', [], $request);

        return $this->slot($roster->fresh(['dutyPoint', 'officer', 'members.officer']));
    }

    /**
     * @return array<string, mixed>
     */
    public function showAssignment(DutyRoster $roster): array
    {
        return $this->slot($roster->load(['dutyPoint', 'officer', 'members.officer']));
    }

    public function removeAssignment(DutyRoster $roster, Officer $actor, Request $request): void
    {
        $roster->members()->delete();
        $roster->delete();
        $this->audit->record($actor, 'roster.removed', 'duty_roster', $roster->id, 'Removed roster assignment', 'warning', [], $request);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function setSupervisor(DutyRoster $roster, array $payload, Officer $actor, Request $request): array
    {
        return $this->updateAssignment($roster, ['supervisorId' => $payload['supervisorId'] ?? null], $actor, $request);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function setOfficers(DutyRoster $roster, array $payload, Officer $actor, Request $request): array
    {
        return $this->updateAssignment($roster, ['officerIds' => $payload['officerIds'] ?? []], $actor, $request);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function setRegularShift(DutyRoster $roster, array $payload, Officer $actor, Request $request): array
    {
        $roster->forceFill([
            'regular_shift' => true,
            'shift_label' => $payload['shiftLabel'] ?? $roster->shift_label,
            'metadata' => array_merge($roster->metadata ?? [], [
                'regularShift' => true,
                'repeatWeekly' => true,
            ]),
        ])->save();

        $this->audit->record($actor, 'roster.regular_shift', 'duty_roster', $roster->id, 'Set regular shift for '.$roster->dutyPoint?->name, 'done', [], $request);

        return $this->slot($roster->fresh(['dutyPoint', 'officer', 'members.officer']));
    }

    public function publish(string $weekStart, Officer $actor, Request $request): int
    {
        $start = Carbon::parse($weekStart)->startOfDay();
        $count = DutyRoster::query()->whereBetween('roster_date', [$start->toDateString(), $start->copy()->addDays(6)->toDateString()])
            ->update(['published' => true]);

        $this->audit->record($actor, 'roster.published', 'duty_roster', null, 'Published roster for week '.$weekStart, 'done', ['slots' => $count], $request);

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function autoFill(string $weekStart, Officer $actor, Request $request): array
    {
        $start = Carbon::parse($weekStart)->startOfDay();
        $end = $start->copy()->addDays(6);
        $assigned = 0;

        foreach (range(0, 6) as $offset) {
            $date = $start->copy()->addDays($offset)->toDateString();
            $vacancies = DutyRoster::query()->whereDate('roster_date', $date)->whereIn('status', ['vacant', 'needs_supervisor'])->get();
            $available = Officer::query()->where('status', 'on_duty')->whereDoesntHave('grants', fn (Builder $q) => $q->where('status', 'active')->where('ends_at', '>', now()))->get();

            foreach ($vacancies as $vacancy) {
                $candidate = $available->shift();
                if (! $candidate) {
                    break;
                }
                $vacancy->forceFill(['officer_id' => $candidate->id, 'status' => 'assigned'])->save();
                $this->syncMembers($vacancy, $candidate->id, [$candidate->id], $vacancy->notes);
                $assigned++;
            }
        }

        $this->audit->record($actor, 'roster.auto_filled', 'duty_roster', null, 'Auto-filled '.$assigned.' roster slots', 'done', [], $request);

        return ['assigned' => $assigned, 'weekStart' => $start->toDateString(), 'weekEnd' => $end->toDateString()];
    }

    /**
     * @return array<string, mixed>
     */
    public function row(DutyPoint $point): array
    {
        $point->loadMissing(['lga', 'state', 'facilities']);

        return [
            'dutyPointId' => $point->id,
            'reference' => $point->reference,
            'name' => $point->name,
            'type' => $point->type,
            'mode' => self::TYPE_MODES[$point->type] ?? 'road',
            'modeLabel' => Str::headline(self::TYPE_MODES[$point->type] ?? 'road'),
            'locationLabel' => self::LOCATION_LABELS[$point->type] ?? Str::headline($point->type),
            'locationDetail' => $point->location_detail,
            'division' => $point->division,
            'stateCode' => $point->state_code,
            'stateName' => $point->state?->name,
            'lgaId' => $point->lga_id,
            'lgaName' => $point->lga?->name,
            'address' => $point->address,
            'landmark' => $point->landmark,
            'latitude' => $point->latitude !== null ? (float) $point->latitude : null,
            'longitude' => $point->longitude !== null ? (float) $point->longitude : null,
            'status' => $point->status,
            'statusLabel' => Str::headline($point->status),
            'shift' => $point->shift_start.' - '.$point->shift_end,
            'officers' => $point->officers_count,
            'grants' => $point->grants_count,
            'facilitiesCount' => $point->facilities->count(),
            'facilitiesUnverified' => $point->facilities->where('status', '!=', 'active')->count(),
            'updatedAt' => $point->updated_at?->toIso8601String(),
            'actions' => ['view', 'edit', ...($point->status === 'active' ? ['deactivate'] : ['reactivate'])],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function slot(DutyRoster $roster): array
    {
        $roster->loadMissing(['dutyPoint', 'officer', 'members.officer']);
        $members = $roster->members->map(fn (DutyRosterMember $member): array => [
            'memberId' => $member->id,
            'officerId' => $member->officer_id,
            'fullName' => $member->officer?->full_name,
            'serviceNumber' => $member->officer?->service_number,
            'rank' => $member->officer?->rank,
            'role' => $member->member_role,
            'status' => $member->status,
        ])->values()->all();
        $shift = self::SHIFTS[$roster->shift] ?? null;

        return [
            'rosterId' => $roster->id,
            'dutyPointId' => $roster->duty_point_id,
            'dutyPoint' => $roster->dutyPoint?->name,
            'date' => $roster->roster_date->format('Y-m-d'),
            'shift' => $roster->shift,
            'shiftLabel' => $roster->shift_label ?? ($shift['label'] ?? Str::headline($roster->shift)),
            'shiftTime' => $shift ? $shift['start'].' - '.$shift['end'] : null,
            'supervisor' => $roster->officer ? $this->officerRow($roster->officer) : null,
            'officers' => $members,
            'officerCount' => count($members),
            'status' => $roster->status,
            'statusLabel' => match ($roster->status) {
                'assigned' => 'Assigned',
                'vacant' => 'Vacant',
                'needs_supervisor' => 'No supervisor',
                'conflict' => 'Conflict',
                'on_leave' => 'On leave',
                default => Str::headline($roster->status),
            },
            'published' => $roster->published,
            'regularShift' => $roster->regular_shift,
            'notes' => $roster->notes,
            'actions' => ['view', 'edit', 'set_regular_shift', 'remove'],
        ];
    }

    /**
     * @param  list<string>  $officerIds
     */
    private function syncMembers(DutyRoster $roster, ?string $supervisorId, array $officerIds, ?string $notes): void
    {
        $roster->members()->delete();

        foreach ($officerIds as $officerId) {
            if ($officerId === $supervisorId) {
                continue;
            }

            DutyRosterMember::create([
                'id' => 'rmem_'.Str::lower((string) Str::ulid()),
                'duty_roster_id' => $roster->id,
                'officer_id' => $officerId,
                'member_role' => 'officer',
                'status' => 'assigned',
                'notes' => $notes,
            ]);
        }

        if ($supervisorId !== null) {
            DutyRosterMember::create([
                'id' => 'rmem_'.Str::lower((string) Str::ulid()),
                'duty_roster_id' => $roster->id,
                'officer_id' => $supervisorId,
                'member_role' => 'supervisor',
                'status' => 'assigned',
                'notes' => $notes,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function facilityContract(DutyPointFacility $facility): array
    {
        return [
            'facilityId' => $facility->id,
            'name' => $facility->name,
            'address' => $facility->address,
            'latitude' => $facility->latitude !== null ? (float) $facility->latitude : null,
            'longitude' => $facility->longitude !== null ? (float) $facility->longitude : null,
            'status' => $facility->status,
            'verified' => $facility->status === 'active',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function officerRow(Officer $officer): array
    {
        $officer->loadMissing('dutyPoint');

        return [
            'officerId' => $officer->id,
            'fullName' => $officer->full_name,
            'serviceNumber' => $officer->service_number,
            'rank' => $officer->rank,
            'unit' => $officer->unit,
            'status' => $officer->status,
            'statusLabel' => match ($officer->status) {
                'on_duty', 'off_duty' => 'Active',
                'pending_activation' => 'Invited',
                default => Str::headline($officer->status),
            },
            'dutyPoint' => $officer->dutyPoint?->name,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function modeStats(string $stateCode): array
    {
        $base = DutyPoint::query()->where('state_code', $stateCode);

        return [
            'all' => (clone $base)->count(),
            'road' => (clone $base)->whereIn('type', self::MODE_TYPES['road'])->count(),
            'sea' => (clone $base)->whereIn('type', self::MODE_TYPES['sea'])->count(),
            'air' => (clone $base)->whereIn('type', self::MODE_TYPES['air'])->count(),
            'rail' => (clone $base)->whereIn('type', self::MODE_TYPES['rail'])->count(),
            'hospitality' => (clone $base)->whereIn('type', self::MODE_TYPES['hospitality'])->count(),
        ];
    }

    private function nextReference(string $stateCode): string
    {
        $prefix = 'DP-'.$stateCode.'-';
        $sequence = DutyPoint::query()->where('reference', 'like', $prefix.'%')->count() + 1;

        do {
            $reference = $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            $sequence++;
        } while (DutyPoint::query()->where('reference', $reference)->exists());

        return $reference;
    }

    private function shiftKey(string $shift): string
    {
        $normalized = Str::lower($shift);

        return match (true) {
            str_contains($normalized, 'night') => 'night',
            str_contains($normalized, 'afternoon') => 'afternoon',
            str_contains($normalized, 'morning') => 'morning',
            str_contains($normalized, 'day') => 'day',
            default => $normalized,
        };
    }
}
