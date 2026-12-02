<?php

namespace App\Services\Emf\Field;

use App\Models\Emf\Alert;
use App\Models\Emf\FieldCheck;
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
        $manifest = Manifest::query()
            ->where('state_code', $officer->state_code)
            ->where('mode', 'hospitality')
            ->where('manifest_number', $query)
            ->first();

        if ($manifest) {
            return $this->found($query, $manifest);
        }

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
     * @return array{found: bool, query: string, message: string, manifest: array<string, mixed>, latestCheck: array<string, mixed>|null}
     */
    private function found(string $query, Manifest $manifest): array
    {
        $check = FieldCheck::query()->where('manifest_id', $manifest->id)->latest('started_at')->first();

        return [
            'found' => true,
            'query' => $query,
            'message' => 'Manifest found.',
            'manifest' => $this->presenter->manifest($manifest, true, true),
            'latestCheck' => $check ? $this->presenter->check($check) : null,
        ];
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
                        'canStartCheck' => false,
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
