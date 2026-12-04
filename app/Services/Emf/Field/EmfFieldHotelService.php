<?php

namespace App\Services\Emf\Field;

use App\Exceptions\NpisApiException;
use App\Models\Emf\DutyPointFacility;
use App\Models\Emf\Manifest;
use App\Models\Emf\ManifestPassenger;
use App\Models\Emf\Officer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EmfFieldHotelService
{
    /**
     * @var array<string, list<array<string, mixed>>>
     */
    private array $remoteHotelCache = [];

    public function __construct(
        private readonly EmfFieldPresenter $presenter,
        private readonly EmfFieldHotelManifestClient $hotelManifests,
    ) {}

    public static function hotelId(string $name): string
    {
        return 'htl_'.substr(hash('sha256', Str::lower(trim($name))), 0, 16);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function hotels(Officer $officer, array $filters = []): array
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $query = $this->baseQuery($officer)
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $like = '%'.$search.'%';
                $builder->where(fn (Builder $inner) => $inner->where('operator', 'like', $like)
                    ->orWhere('route_origin', 'like', $like));
            });

        $operators = (clone $query)->distinct()->pluck('operator')->all();

        // Hospitality manifests are owned by the hotel service, so its hotel
        // registry is listed alongside anything recorded in the EMF tables.
        $items = collect($this->remoteHotels($officer, $search))
            ->mapWithKeys(function (array $hotel): array {
                $name = trim((string) ($hotel['name'] ?? ''));

                return $name === '' ? [] : [self::hotelId($name) => $this->remoteSummary($hotel)];
            });

        // Hotels assigned to the officer's duty point are listed even before any
        // manifest has been submitted for them.
        foreach ($this->assignedFacilities($officer, $search) as $facility) {
            $hotelId = self::hotelId($facility->name);

            if ($items->has($hotelId)) {
                continue;
            }

            $items->put($hotelId, $this->facilitySummary($facility));
        }

        foreach ($operators as $name) {
            $summary = $this->hotelSummary($officer, (string) $name);
            $existing = $items->get($summary['hotelId']);

            $items->put($summary['hotelId'], is_array($existing) ? $this->mergeHotelSummary($summary, $existing) : $summary);
        }

        $items = $items->sortBy(static fn (array $hotel): string => Str::lower((string) $hotel['name']))->values()->all();

        return [
            'data' => $items,
            'count' => count($items),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function hotel(Officer $officer, string $hotelId): array
    {
        $name = $this->operatorForId($officer, $hotelId);
        $recent = $this->baseQuery($officer)->where('operator', $name)->latest('created_at')->limit(10)->get();
        $summary = $this->hotelSummary($officer, $name);
        $remote = $this->remoteHotelById($officer, $hotelId);

        return [
            'hotel' => $remote === null ? $summary : $this->mergeHotelSummary($summary, $this->remoteSummary($remote)),
            'recentManifests' => $recent->map(fn (Manifest $manifest): array => $this->manifestSummary($manifest))->values()->all(),
            'stats' => [
                'manifestsLast7Days' => $this->baseQuery($officer)->where('operator', $name)->where('created_at', '>=', now()->subDays(7))->count(),
                'manifestsLast30Days' => $this->baseQuery($officer)->where('operator', $name)->where('created_at', '>=', now()->subDays(30))->count(),
                'guestsLast30Days' => $this->baseQuery($officer)->where('operator', $name)->where('created_at', '>=', now()->subDays(30))->sum('passenger_count'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function manifests(Officer $officer, string $hotelId, array $filters): array
    {
        $name = $this->operatorForId($officer, $hotelId);
        [$from, $to, $label] = $this->range($filters);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['pageSize'] ?? 25)));

        $query = $this->baseQuery($officer)
            ->where('operator', $name)
            ->when($from, fn (Builder $builder, Carbon $date) => $builder->where('created_at', '>=', $date))
            ->when($to, fn (Builder $builder, Carbon $date) => $builder->where('created_at', '<=', $date))
            ->when($filters['search'] ?? null, function (Builder $builder, string $search): void {
                $like = '%'.$search.'%';
                $builder->where(fn (Builder $inner) => $inner->where('manifest_number', 'like', $like)
                    ->orWhere('route_destination', 'like', $like));
            });

        $total = (clone $query)->count();
        $items = $query->orderByDesc('created_at')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
            ->map(fn (Manifest $manifest): array => $this->manifestSummary($manifest))->values()->all();

        return [
            'hotel' => $this->hotelSummary($officer, $name),
            'range' => $label,
            'from' => $from?->toIso8601String(),
            'to' => $to?->toIso8601String(),
            'data' => $items,
            'counts' => [
                'manifests' => $total,
                'guests' => (clone $query)->sum('passenger_count'),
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
    public function calendar(Officer $officer, string $hotelId, ?string $month = null, ?string $date = null): array
    {
        $name = $this->operatorForId($officer, $hotelId);
        $month = $month ?: now()->format('Y-m');
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $manifests = $this->baseQuery($officer)
            ->where('operator', $name)
            ->whereBetween('created_at', [$start, $end])
            ->get()
            ->groupBy(fn (Manifest $manifest): string => $manifest->created_at->format('Y-m-d'));

        $days = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $key = $day->format('Y-m-d');
            $count = $manifests->get($key, collect())->count();
            $days[] = [
                'date' => $key,
                'day' => (int) $day->format('j'),
                'weekday' => $day->format('D'),
                'hasManifest' => $count > 0,
                'manifestCount' => $count,
                'isToday' => $day->isToday(),
                'isSelected' => $date === $key,
            ];
        }

        $selected = $date ? $manifests->get($date, collect())->map(fn (Manifest $manifest): array => $this->manifestSummary($manifest))->values()->all() : [];

        return [
            'hotel' => $this->hotelSummary($officer, $name),
            'month' => $start->format('Y-m'),
            'monthLabel' => $start->format('F Y'),
            'selectedDate' => $date,
            'selectedDateManifests' => $selected,
            'selectedDateMessage' => $date && $selected === [] ? 'No manifest submitted for '.Carbon::parse($date)->format('j M Y') : null,
            'days' => $days,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function guests(Officer $officer, Manifest $manifest, array $filters): array
    {
        if ($manifest->state_code !== null && $manifest->state_code !== $officer->state_code) {
            throw NpisApiException::make(404, 'NOT_FOUND', 'This register is outside your state command.');
        }

        $manifest->loadMissing(['passengers']);
        $tab = (string) ($filters['tab'] ?? 'all');
        $search = trim((string) ($filters['search'] ?? ''));

        $guests = $manifest->passengers->map(fn (ManifestPassenger $passenger): array => $this->presenter->passenger($passenger));
        $needsAction = static fn (array $guest): bool => in_array($guest['verdict'], ['flagged', 'mismatch', 'unverified'], true);
        $filtered = $guests
            ->when($search !== '', function (Collection $collection) use ($search): Collection {
                $needle = Str::lower($search);

                return $collection->filter(fn (array $guest): bool => str_contains(Str::lower((string) $guest['fullName']), $needle)
                    || str_contains(Str::lower((string) $guest['room']), $needle)
                    || str_contains((string) $guest['ninMasked'], $search));
            })
            ->when($tab === 'need_action', fn (Collection $collection): Collection => $collection->filter($needsAction))
            ->when($tab === 'verified', fn (Collection $collection): Collection => $collection->filter(
                static fn (array $guest): bool => $guest['verdict'] === 'clear' && $guest['checkedAt'] !== null
            ))
            ->values();

        $listed = $guests->count();

        return [
            'manifest' => $this->presenter->manifest($manifest),
            'tab' => $tab,
            'counts' => [
                'all' => $listed,
                'guests' => $listed,
                'listed' => $listed,
                'needAction' => $guests->filter($needsAction)->count(),
                'verified' => $guests->filter(static fn (array $guest): bool => $guest['verdict'] === 'clear' && $guest['checkedAt'] !== null)->count(),
                'pending' => $guests->filter(static fn (array $guest): bool => $guest['verdict'] === 'clear' && $guest['checkedAt'] === null)->count(),
            ],
            'data' => $filtered->all(),
            'passengers' => $filtered->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function hotelSummary(Officer $officer, string $name): array
    {
        $manifests = $this->baseQuery($officer)->where('operator', $name)->get();
        $latest = $manifests->sortByDesc('created_at')->first();
        $needAction = $manifests->sum(fn (Manifest $manifest): int => $this->needActionCount($manifest));
        $facility = $this->facilityForName($officer, $name);
        $facilityMetadata = $facility?->metadata;
        $metadata = (array) ($facilityMetadata ?? []);
        $latestAddress = $latest?->route_origin;
        $latestCategory = $latest?->property_type;

        return [
            'hotelId' => self::hotelId($name),
            'name' => $name,
            'address' => $latestAddress ?? $facility?->address,
            'category' => $latestCategory ?? ($metadata['category'] ?? null),
            'manifestCount' => $manifests->count(),
            'activeManifests' => $manifests->whereNull('checked_at')->count(),
            'needAction' => $needAction,
            'lastManifestAt' => $latest?->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function manifestSummary(Manifest $manifest): array
    {
        $manifest->loadMissing(['passengers']);
        $needAction = $this->needActionCount($manifest);
        $verified = $manifest->passengers->filter(fn (ManifestPassenger $passenger): bool => $passenger->verdict === 'clear' && $passenger->checked_at !== null)->count();
        $status = match (true) {
            $manifest->checked_at !== null => 'checked',
            $needAction > 0 => 'needs_action',
            default => 'pending',
        };

        return [
            'manifestId' => $manifest->id,
            'manifestNumber' => $manifest->manifest_number,
            'operator' => $manifest->operator,
            'propertyType' => $manifest->property_type,
            'address' => $manifest->route_origin,
            'submittedAt' => $manifest->created_at?->toIso8601String(),
            'guestCount' => $manifest->passenger_count ?: $manifest->passengers->count(),
            'roomCount' => $manifest->seats ?: $manifest->passengers->count(),
            'verifiedCount' => $verified,
            'needActionCount' => $needAction,
            'checkedAt' => $manifest->checked_at?->toIso8601String(),
            'status' => $status,
            'verdict' => $manifest->verdict,
        ];
    }

    /**
     * Shape a hotel-management manifest into the field search contract.
     *
     * @param  array{manifest: array<string, mixed>, guests: list<array<string, mixed>>}  $payload
     * @return array<string, mixed>
     */
    public function externalManifest(array $payload): array
    {
        $manifest = $payload['manifest'];
        $guests = $payload['guests'];
        $hotelName = (string) ($manifest['hotelName'] ?? '');
        $address = $manifest['hotelAddress'] ?? null;
        $category = $manifest['category'] ?? null;
        $listed = (int) ($manifest['totalGuests'] ?? 0) ?: count($guests);
        $manifestNumber = $manifest['manifestNumber'] ?? null;

        return [
            'manifestId' => 'htl_'.($manifest['id'] ?? ''),
            'manifestNumber' => $manifestNumber,
            'reference' => $manifestNumber,
            'manifestType' => 'hospitality',
            'mode' => 'hospitality',
            'operator' => $hotelName,
            'hotelName' => $hotelName,
            'hotel' => [
                'hotelId' => self::hotelId($hotelName),
                'name' => $hotelName,
                'address' => $address,
                'category' => $category,
                'roomCount' => $listed,
                'guestCount' => $listed,
            ],
            'submittedAt' => $manifest['submittedAt'] ?? null,
            'vehicleRegistration' => null,
            'vehicleType' => null,
            'propertyType' => $category,
            'category' => $category,
            'guestCount' => $listed,
            'roomCount' => $listed,
            'driverName' => null,
            'route' => [
                'origin' => $address,
                'destination' => null,
            ],
            'property' => [
                'hotelId' => self::hotelId($hotelName),
                'name' => $hotelName,
                'address' => $address,
                'category' => $category,
                'roomCount' => $listed,
                'guestCount' => $listed,
            ],
            'seats' => $listed,
            'passengerCount' => $listed,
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
                'listed' => $listed,
                'clearedAtBooking' => 0,
                'flaggedAtBooking' => 0,
            ],
            'tracking' => [
                'lastEvent' => null,
                'events' => [],
            ],
            'passengers' => array_map(fn (array $guest): array => $this->externalGuest($guest), $guests),
        ];
    }

    /**
     * @param  array<string, mixed>  $guest
     * @return array<string, mixed>
     */
    private function externalGuest(array $guest): array
    {
        $name = (string) ($guest['fullName'] ?? '');
        $room = $guest['room'] ?? null;
        $sex = $guest['sex'] ?? null;
        $photoUrl = $guest['photoUrl'] ?? null;
        $ninMasked = $guest['ninMasked'] ?? $this->mask($guest['nin'] ?? null);
        $phoneMasked = $guest['phoneMasked'] ?? $this->mask($guest['phone'] ?? null);
        $checkInAt = $guest['checkInAt'] ?? null;
        $checkOutAt = $guest['checkOutAt'] ?? null;
        $checkInDate = $guest['checkInDate'] ?? $this->datePart($checkInAt);
        $checkInTime = $guest['checkInTime'] ?? $this->timePart($checkInAt);
        $status = (string) ($guest['verificationState'] ?? 'unverified');

        // The hotel service sends the stay date separately from the front-desk
        // check-in time, so combine them into an ISO timestamp the app can read.
        if ($checkInDate !== null && $checkInTime !== null && ($checkInAt === null || ! str_contains($checkInAt, 'T'))) {
            $checkInAt = $checkInDate.'T'.(strlen($checkInTime) === 5 ? $checkInTime.':00' : $checkInTime);
        }

        return [
            'passengerId' => 'pax_htl_'.($guest['id'] ?? ''),
            'guestId' => 'pax_htl_'.($guest['id'] ?? ''),
            'seat' => $room,
            'room' => $room,
            'fullName' => $name,
            'guestName' => $name,
            'name' => $name,
            'initials' => $this->initials($name),
            'photoUrl' => $photoUrl,
            'age' => $guest['age'] ?? null,
            'sex' => $sex,
            'verdict' => 'unverified',
            'status' => $status,
            'verificationState' => $status,
            'verification' => $status,
            'ninMasked' => $ninMasked,
            'phoneMasked' => $phoneMasked,
            'checkInAt' => $checkInAt,
            'checkInDate' => $checkInDate,
            'checkInTime' => $checkInTime,
            'checkOutAt' => $checkOutAt,
            'checkOutDate' => $guest['checkOutDate'] ?? $this->datePart($checkOutAt),
            'checkedAt' => null,
            'booking' => [
                'fullName' => $name,
                'sex' => $sex,
                'dob' => $guest['dob'] ?? null,
            ],
            'actions' => ['flag', 'reveal'],
            'identity' => [
                'record' => [
                    'fullName' => $name,
                    'name' => $name,
                    'sex' => $sex,
                    'dob' => $guest['dob'] ?? null,
                    'dateOfBirth' => $guest['dob'] ?? null,
                    'phoneMasked' => $phoneMasked,
                    'photoUrl' => $photoUrl,
                ],
                'manifestRecord' => [
                    'fullName' => $name,
                    'name' => $name,
                    'dob' => $guest['dob'] ?? null,
                    'dateOfBirth' => $guest['dob'] ?? null,
                    'sex' => $sex,
                    'phone' => $guest['phone'] ?? null,
                    'phoneMasked' => $phoneMasked,
                    'photoUrl' => $photoUrl,
                    'room' => $room,
                    'checkInAt' => $checkInAt,
                    'checkOutAt' => $checkOutAt,
                ],
                'ninRecord' => [
                    'fullName' => $name,
                    'name' => $name,
                    'dob' => $guest['dob'] ?? null,
                    'dateOfBirth' => $guest['dob'] ?? null,
                    'sex' => $sex,
                    'phone' => $guest['phone'] ?? null,
                    'phoneMasked' => $phoneMasked,
                    'photoUrl' => $photoUrl,
                ],
                'matches' => [
                    'name' => true,
                    'sex' => true,
                    'phone' => true,
                ],
                'age' => $guest['age'] ?? null,
                'sex' => $sex,
                'ninMasked' => $ninMasked,
                'photoUrl' => $photoUrl,
                'verifiedAt' => null,
            ],
        ];
    }

    /**
     * @return Builder<Manifest>
     */
    private function baseQuery(Officer $officer): Builder
    {
        return Manifest::query()
            ->where('mode', 'hospitality')
            ->where('state_code', $officer->state_code)
            ->when($officer->duty_point_id, fn (Builder $query, string $point) => $query->where(fn (Builder $inner) => $inner->whereNull('duty_point_id')->orWhere('duty_point_id', $point)));
    }

    private function operatorForId(Officer $officer, string $hotelId): string
    {
        $operators = $this->baseQuery($officer)->distinct()->pluck('operator')->all();

        foreach ($operators as $operator) {
            if (self::hotelId((string) $operator) === $hotelId) {
                return (string) $operator;
            }
        }

        foreach ($this->assignedFacilities($officer) as $facility) {
            if (self::hotelId($facility->name) === $hotelId) {
                return $facility->name;
            }
        }

        $remote = $this->remoteHotelById($officer, $hotelId);

        if ($remote !== null) {
            return (string) $remote['name'];
        }

        throw NpisApiException::make(404, 'NOT_FOUND', 'Hotel not found in your duty area.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function remoteHotels(Officer $officer, string $search = ''): array
    {
        $key = (string) $officer->state_code.'|'.$search;

        return $this->remoteHotelCache[$key] ??= $this->hotelManifests->hotels($officer, $search);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function remoteHotelById(Officer $officer, string $hotelId): ?array
    {
        foreach ($this->remoteHotels($officer) as $hotel) {
            $name = trim((string) ($hotel['name'] ?? ''));

            if ($name !== '' && self::hotelId($name) === $hotelId) {
                return $hotel;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $hotel
     * @return array<string, mixed>
     */
    private function remoteSummary(array $hotel): array
    {
        return [
            'hotelId' => self::hotelId((string) $hotel['name']),
            'name' => (string) $hotel['name'],
            'address' => $hotel['address'] ?? null,
            'category' => $hotel['category'] ?? null,
            'manifestCount' => (int) ($hotel['manifestCount'] ?? 0),
            'activeManifests' => 0,
            'needAction' => 0,
            'lastManifestAt' => $hotel['lastManifestAt'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $local
     * @param  array<string, mixed>  $remote
     * @return array<string, mixed>
     */
    private function mergeHotelSummary(array $local, array $remote): array
    {
        $local['address'] ??= $remote['address'] ?? null;
        $local['category'] ??= $remote['category'] ?? null;

        if ((int) ($remote['manifestCount'] ?? 0) > (int) $local['manifestCount']) {
            $local['manifestCount'] = (int) $remote['manifestCount'];
            $local['lastManifestAt'] = $remote['lastManifestAt'] ?? $local['lastManifestAt'];
        }

        return $local;
    }

    /**
     * Hotels registered against the officer's duty point.
     *
     * @return Collection<int, DutyPointFacility>
     */
    private function assignedFacilities(Officer $officer, string $search = ''): Collection
    {
        if ($officer->duty_point_id === null) {
            return collect();
        }

        return DutyPointFacility::query()
            ->where('duty_point_id', $officer->duty_point_id)
            ->where('status', 'active')
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $like = '%'.$search.'%';
                $builder->where(fn (Builder $inner) => $inner->where('name', 'like', $like)
                    ->orWhere('address', 'like', $like));
            })
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function facilitySummary(DutyPointFacility $facility): array
    {
        return [
            'hotelId' => self::hotelId($facility->name),
            'name' => $facility->name,
            'address' => $facility->address,
            'category' => null,
            'manifestCount' => 0,
            'activeManifests' => 0,
            'needAction' => 0,
            'lastManifestAt' => null,
        ];
    }

    private function facilityForName(Officer $officer, string $name): ?DutyPointFacility
    {
        $hotelId = self::hotelId($name);

        return $this->assignedFacilities($officer)->first(
            static fn (DutyPointFacility $facility): bool => self::hotelId($facility->name) === $hotelId
        );
    }

    private function needActionCount(Manifest $manifest): int
    {
        $manifest->loadMissing('passengers');

        return $manifest->passengers->filter(fn (ManifestPassenger $passenger): bool => in_array($passenger->verdict, ['flagged', 'mismatch', 'unverified'], true))->count();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: Carbon|null, 1: Carbon|null, 2: string}
     */
    private function range(array $filters): array
    {
        if (! empty($filters['date'])) {
            $date = Carbon::parse((string) $filters['date']);

            return [$date->copy()->startOfDay(), $date->copy()->endOfDay(), 'date'];
        }

        if (! empty($filters['from']) || ! empty($filters['to'])) {
            return [
                ! empty($filters['from']) ? Carbon::parse((string) $filters['from'])->startOfDay() : null,
                ! empty($filters['to']) ? Carbon::parse((string) $filters['to'])->endOfDay() : null,
                'custom',
            ];
        }

        $range = (string) ($filters['range'] ?? '7d');

        return match ($range) {
            '30d' => [now()->subDays(30), now(), '30d'],
            'all' => [null, null, 'all'],
            default => [now()->subDays(7), now(), '7d'],
        };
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

        return str_repeat('•', max(0, strlen($value) - 4)).substr($value, -4);
    }

    private function datePart(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr($value, 0, 10);
    }

    private function timePart(?string $value): ?string
    {
        if ($value === null || ! str_contains($value, 'T')) {
            return null;
        }

        return substr($value, 11, 5);
    }
}
