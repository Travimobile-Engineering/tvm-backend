<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\Alert;
use App\Models\Emf\CaseFile;
use App\Models\Emf\DutyPoint;
use App\Models\Emf\Incident;
use App\Models\Emf\Manifest;
use App\Models\Emf\Officer;
use App\Models\Emf\Poi;
use App\Models\Emf\WatchlistEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class EmfConsoleService
{
    /**
     * @return array<string, mixed>
     */
    public function bootstrap(Officer $officer): array
    {
        $officer->loadMissing(['state', 'lga']);

        $stateCode = (string) $officer->state_code;
        $bounds = $this->stateBounds($stateCode);
        $dutyPoint = $officer->dutyPoint()->first();

        $center = null;
        $dutyPointLatitude = data_get($dutyPoint, 'latitude');
        $dutyPointLongitude = data_get($dutyPoint, 'longitude');

        if ($dutyPointLatitude !== null && $dutyPointLongitude !== null) {
            $center = [
                'latitude' => (float) $dutyPointLatitude,
                'longitude' => (float) $dutyPointLongitude,
            ];
        } elseif ($bounds !== null) {
            $center = [
                'latitude' => round(($bounds['minLatitude'] + $bounds['maxLatitude']) / 2, 6),
                'longitude' => round(($bounds['minLongitude'] + $bounds['maxLongitude']) / 2, 6),
            ];
        }

        return [
            'officer' => [
                'officerId' => $officer->id,
                'fullName' => $officer->full_name,
                'rank' => $officer->rank,
                'serviceNumber' => $officer->service_number,
                'role' => $officer->role,
                'roleLabel' => $officer->roleLabel(),
                'permissions' => $officer->permissions(),
                'stateCode' => $officer->state_code,
                'stateName' => $officer->state?->name,
                'lgaName' => $officer->lga?->name,
                'dutyPointId' => $officer->duty_point_id,
                'dutyPointName' => data_get($dutyPoint, 'name'),
            ],
            'scope' => [
                'stateCode' => $officer->state_code,
                'stateName' => $officer->state?->name,
                'lgaId' => $officer->lga_id,
                'lgaName' => $officer->lga?->name,
            ],
            'map' => [
                'defaultCenter' => $center,
                'defaultZoom' => (int) config('emf.console.map_default_zoom', 12),
                'defaultBounds' => $bounds,
                'maxFeaturesPerLayer' => (int) config('emf.console.max_features_per_layer', 2000),
                'styles' => array_values((array) config('emf.console.map_styles', [])),
                'baseLayers' => array_values((array) config('emf.console.base_layers', [])),
                'layerCounts' => $this->counts($officer, []),
            ],
            'layers' => $this->layerCatalog(),
            'modes' => $this->modes(),
            'alertSeverities' => $this->alertSeverities(),
            'capabilities' => [
                'canViewAlerts' => $officer->hasPermission('alerts:read'),
                'canRespondToAlerts' => $officer->hasPermission('alerts:respond'),
                'canViewDutyPoints' => $officer->hasPermission('duty:read'),
                'canManageDutyPoints' => $officer->hasPermission('duty:manage'),
                'canViewWatchlist' => $officer->hasPermission('watchlist:read'),
                'canManageWatchlist' => $officer->hasPermission('watchlist:manage'),
                'canViewIncidents' => $officer->hasPermission('incidents:read'),
                'canViewCases' => $officer->hasPermission('cases:read'),
                'canViewOfficers' => $officer->hasPermission('officers:read'),
                'canViewAnalytics' => $officer->hasPermission('analytics:read'),
            ],
            'stream' => [
                'path' => 'v1/manifest-checker/alerts/stream',
                'transport' => 'sse',
                'reconnectSeconds' => (int) config('emf.console.stream_reconnect_seconds', 5),
                'streamSeconds' => (int) config('emf.console.stream_seconds', 25),
            ],
            'serverTime' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function mapFeatures(Officer $officer, array $filters): array
    {
        $stateCode = (string) $officer->state_code;
        $layers = $this->requestedLayers($filters['layers'] ?? null);
        $modes = $this->requestedModes($filters['modes'] ?? null);
        $bbox = $this->parseBbox($filters['bbox'] ?? null);
        $term = trim((string) ($filters['q'] ?? ''));
        $max = (int) config('emf.console.max_features_per_layer', 2000);

        $features = [];
        $truncated = [];

        if (in_array('duty_points', $layers, true)) {
            [$pointFeatures, $isTruncated] = $this->dutyPointFeatures($stateCode, $bbox, $modes, $term, $max);
            $features = [...$features, ...$pointFeatures];
            $truncated['duty_points'] = $isTruncated;
        }

        $poiCategories = $this->poiCategoriesForLayers($layers);

        if ($poiCategories !== []) {
            [$poiFeatures, $poiTruncated] = $this->poiFeatures($stateCode, $poiCategories, $bbox, $modes, $term, $max);
            $features = [...$features, ...$poiFeatures];
            $truncated = [...$truncated, ...$poiTruncated];
        }

        if (in_array('alerts', $layers, true) && $officer->hasPermission('alerts:read')) {
            [$alertFeatures, $isTruncated] = $this->alertFeatures($stateCode, $bbox, $modes, $term, $max);
            $features = [...$features, ...$alertFeatures];
            $truncated['alerts'] = $isTruncated;
        }

        $inView = array_fill_keys($layers, 0);

        foreach ($features as $feature) {
            $layer = (string) ($feature['properties']['layer'] ?? '');

            if (isset($inView[$layer])) {
                $inView[$layer]++;
            }
        }

        return [
            'type' => 'FeatureCollection',
            'features' => array_values($features),
            'meta' => [
                'stateCode' => $stateCode,
                'serverTime' => now()->toIso8601String(),
                'bbox' => $bbox,
                'layers' => $layers,
                'modes' => $modes,
                'counts' => $this->counts($officer, $modes),
                'inView' => $inView,
                'truncated' => $truncated,
                'maxFeaturesPerLayer' => $max,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function search(Officer $officer, string $term): array
    {
        $term = trim($term);
        $like = '%'.$term.'%';
        $stateCode = (string) $officer->state_code;

        $manifests = Manifest::query()
            ->where('state_code', $stateCode)
            ->where(function (Builder $query) use ($like): void {
                $query->where('manifest_number', 'like', $like)
                    ->orWhere('vehicle_registration', 'like', $like)
                    ->orWhereHas('passengers', fn (Builder $passenger) => $passenger
                        ->where('full_name', 'like', $like)
                        ->orWhere('nin', 'like', $like)
                        ->orWhere('phone', 'like', $like));
            })
            ->with('dutyPoint')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (Manifest $manifest): array => $this->result(
                'manifest',
                $manifest->id,
                $manifest->manifest_number,
                trim($manifest->vehicle_registration.' · '.$manifest->route_origin.' → '.$manifest->route_destination, ' ·'),
                $manifest->verdict,
                $this->targetFromPoint($manifest->dutyPoint, 14),
            ))->all();

        $watchlist = WatchlistEntry::query()
            ->where(fn (Builder $query) => $query
                ->where('full_name', 'like', $like)
                ->orWhere('nin', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('plate_number', 'like', $like))
            ->limit(5)
            ->get()
            ->map(fn (WatchlistEntry $entry): array => $this->result(
                'watchlist',
                $entry->id,
                (string) ($entry->full_name ?? $entry->entry_number),
                $entry->entry_number.' · '.ucfirst((string) $entry->risk),
                $entry->risk,
                null,
            ))->all();

        $incidents = Incident::query()
            ->where('state_code', $stateCode)
            ->where(fn (Builder $query) => $query
                ->where('incident_number', 'like', $like)
                ->orWhere('title', 'like', $like)
                ->orWhere('location', 'like', $like))
            ->latest('reported_at')
            ->limit(5)
            ->get()
            ->map(fn (Incident $incident): array => $this->result(
                'incident',
                $incident->id,
                $incident->incident_number,
                $incident->title.' · '.$incident->location,
                $incident->severity,
                $this->targetFromCoordinates($incident->gps_latitude, $incident->gps_longitude, 15),
            ))->all();

        $cases = CaseFile::query()
            ->where(fn (Builder $query) => $query
                ->where('case_number', 'like', $like)
                ->orWhere('title', 'like', $like))
            ->limit(5)
            ->get()
            ->map(fn (CaseFile $case): array => $this->result(
                'case',
                $case->id,
                $case->case_number,
                $case->title,
                $case->status,
                null,
            ))->all();

        $officers = Officer::query()
            ->where('state_code', $stateCode)
            ->where(fn (Builder $query) => $query
                ->where('full_name', 'like', $like)
                ->orWhere('service_number', 'like', $like))
            ->with('dutyPoint')
            ->limit(5)
            ->get()
            ->map(fn (Officer $match): array => $this->result(
                'officer',
                $match->id,
                $match->full_name,
                $match->service_number.' · '.$match->rank,
                $match->status,
                $this->targetFromPoint($match->dutyPoint, 15),
            ))->all();

        $dutyPoints = DutyPoint::query()
            ->where('state_code', $stateCode)
            ->where(fn (Builder $query) => $query
                ->where('name', 'like', $like)
                ->orWhere('address', 'like', $like))
            ->with('lga')
            ->limit(5)
            ->get()
            ->map(fn (DutyPoint $point): array => $this->result(
                'duty_point',
                $point->id,
                $point->name,
                trim((string) data_get($point, 'lga.name', '').' · '.$point->address, ' ·'),
                $point->status,
                $this->targetFromPoint($point, 15),
            ))->all();

        $pois = Poi::query()
            ->where('state_code', $stateCode)
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->where('name', 'like', $like)
                ->orWhere('address', 'like', $like))
            ->with('lga')
            ->limit(5)
            ->get()
            ->map(fn (Poi $poi): array => $this->result(
                'poi',
                $poi->id,
                $poi->name,
                trim((string) data_get($poi, 'lga.name', '').' · '.$poi->address, ' ·'),
                null,
                $this->targetFromCoordinates($poi->latitude, $poi->longitude, 15),
            ))->all();

        $groups = [
            'manifests' => $manifests,
            'watchlist' => $watchlist,
            'incidents' => $incidents,
            'cases' => $cases,
            'officers' => $officers,
            'dutyPoints' => $dutyPoints,
            'pois' => $pois,
        ];

        return [
            'query' => $term,
            'total' => array_sum(array_map('count', $groups)),
            'groups' => $groups,
            'serverTime' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array{minLatitude: float, minLongitude: float, maxLatitude: float, maxLongitude: float}|null  $bbox
     * @param  list<string>  $modes
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function dutyPointFeatures(string $stateCode, ?array $bbox, array $modes, string $term, int $max): array
    {
        $query = DutyPoint::query()
            ->where('state_code', $stateCode)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->when($bbox !== null, fn (Builder $builder) => $builder
                ->whereBetween('latitude', [$bbox['minLatitude'], $bbox['maxLatitude']])
                ->whereBetween('longitude', [$bbox['minLongitude'], $bbox['maxLongitude']]))
            ->when($modes !== [], fn (Builder $builder) => $builder->whereIn('type', $this->dutyPointTypesForModes($modes)))
            ->when($term !== '', fn (Builder $builder) => $builder->where(fn (Builder $inner) => $inner
                ->where('name', 'like', '%'.$term.'%')
                ->orWhere('address', 'like', '%'.$term.'%')));

        $points = $query->with('lga')->orderBy('name')->limit($max)->get();
        $alertCounts = $this->activeAlertCounts($stateCode, $points->pluck('id')->all());

        $features = $points->map(fn (DutyPoint $point): array => [
            'type' => 'Feature',
            'id' => $point->id,
            'geometry' => [
                'type' => 'Point',
                'coordinates' => [(float) $point->longitude, (float) $point->latitude],
            ],
            'properties' => [
                'kind' => 'duty_point',
                'dutyPointId' => $point->id,
                'name' => $point->name,
                'type' => $point->type,
                'layer' => 'duty_points',
                'modes' => array_values(array_filter([(string) config("emf.duty_point_modes.{$point->type}", '')])),
                'stateCode' => $point->state_code,
                'lgaName' => $point->lga?->name,
                'address' => $point->address,
                'shift' => $point->shift_start.'-'.$point->shift_end,
                'shiftStart' => $point->shift_start,
                'shiftEnd' => $point->shift_end,
                'status' => $point->status,
                'officersOnDuty' => $point->officers_count,
                'grants' => $point->grants_count,
                'activeAlerts' => (int) ($alertCounts[$point->id] ?? 0),
            ],
        ])->values()->all();

        return [$features, $points->count() >= $max];
    }

    /**
     * @param  list<string>  $categories
     * @param  array{minLatitude: float, minLongitude: float, maxLatitude: float, maxLongitude: float}|null  $bbox
     * @param  list<string>  $modes
     * @return array{0: list<array<string, mixed>>, 1: array<string, bool>}
     */
    private function poiFeatures(string $stateCode, array $categories, ?array $bbox, array $modes, string $term, int $max): array
    {
        $pois = Poi::query()
            ->where('state_code', $stateCode)
            ->where('is_active', true)
            ->whereIn('category', $categories)
            ->when($bbox !== null, fn (Builder $builder) => $builder
                ->whereBetween('latitude', [$bbox['minLatitude'], $bbox['maxLatitude']])
                ->whereBetween('longitude', [$bbox['minLongitude'], $bbox['maxLongitude']]))
            ->when($modes !== [], fn (Builder $builder) => $builder->whereIn('category', $this->poiCategoriesForModes($modes)))
            ->when($term !== '', fn (Builder $builder) => $builder->where(fn (Builder $inner) => $inner
                ->where('name', 'like', '%'.$term.'%')
                ->orWhere('address', 'like', '%'.$term.'%')))
            ->with('lga')
            ->orderBy('name')
            ->limit($max)
            ->get();

        $features = $pois->map(function (Poi $poi): array {
            $layer = (string) ($this->poiLayerForCategory($poi->category) ?? $poi->category);

            return [
                'type' => 'Feature',
                'id' => $poi->id,
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [(float) $poi->longitude, (float) $poi->latitude],
                ],
                'properties' => [
                    'kind' => 'poi',
                    'poiId' => $poi->id,
                    'name' => $poi->name,
                    'category' => $poi->category,
                    'layer' => $layer,
                    'modes' => array_values(array_filter([(string) config("emf.poi_category_modes.{$poi->category}", '')])),
                    'stateCode' => $poi->state_code,
                    'lgaName' => $poi->lga?->name,
                    'address' => $poi->address,
                    'source' => $poi->source,
                ],
            ];
        })->values()->all();

        $truncated = [];

        foreach ($categories as $category) {
            $layer = (string) ($this->poiLayerForCategory($category) ?? $category);
            $count = $pois->where('category', $category)->count();
            $truncated[$layer] = $count >= $max;
        }

        return [$features, $truncated];
    }

    /**
     * @param  array{minLatitude: float, minLongitude: float, maxLatitude: float, maxLongitude: float}|null  $bbox
     * @param  list<string>  $modes
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function alertFeatures(string $stateCode, ?array $bbox, array $modes, string $term, int $max): array
    {
        $alerts = Alert::query()
            ->with('dutyPoint')
            ->where('state_code', $stateCode)
            ->whereIn('status', (array) config('emf.console.alert_active_statuses', []))
            ->when($modes !== [], fn (Builder $builder) => $builder->whereIn('mode', $modes))
            ->when($term !== '', fn (Builder $builder) => $builder->where('title', 'like', '%'.$term.'%'))
            ->latest('detected_at')
            ->limit(min($max, 500))
            ->get();

        $features = [];

        foreach ($alerts as $alert) {
            $latitude = $alert->latitude ?? data_get($alert, 'dutyPoint.latitude');
            $longitude = $alert->longitude ?? data_get($alert, 'dutyPoint.longitude');

            if ($latitude === null || $longitude === null) {
                continue;
            }

            $latitude = (float) $latitude;
            $longitude = (float) $longitude;

            if ($bbox !== null && ($latitude < $bbox['minLatitude'] || $latitude > $bbox['maxLatitude']
                || $longitude < $bbox['minLongitude'] || $longitude > $bbox['maxLongitude'])) {
                continue;
            }

            $features[] = [
                'type' => 'Feature',
                'id' => $alert->id,
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [$longitude, $latitude],
                ],
                'properties' => [
                    'kind' => 'alert',
                    'alertId' => $alert->id,
                    'alertNumber' => $alert->alert_number,
                    'title' => $alert->title,
                    'type' => $alert->type,
                    'severity' => $this->severityFor($alert),
                    'mode' => $alert->mode,
                    'status' => $alert->status,
                    'detectedAt' => $alert->detected_at->toIso8601String(),
                    'slaRemainingSeconds' => max(0, $alert->sla_seconds - (int) $alert->detected_at->diffInSeconds($alert->acknowledged_at ?? now())),
                    'dutyPointId' => $alert->duty_point_id,
                    'layer' => 'alerts',
                ],
            ];
        }

        return [array_slice($features, 0, $max), $alerts->count() >= min($max, 500)];
    }

    /**
     * @param  list<string>  $modes
     * @return array<string, int>
     */
    private function counts(Officer $officer, array $modes): array
    {
        $stateCode = (string) $officer->state_code;

        $counts = [
            'duty_points' => DutyPoint::query()
                ->where('state_code', $stateCode)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->when($modes !== [], fn (Builder $builder) => $builder->whereIn('type', $this->dutyPointTypesForModes($modes)))
                ->count(),
        ];

        $poiCounts = Poi::query()
            ->where('state_code', $stateCode)
            ->where('is_active', true)
            ->when($modes !== [], fn (Builder $builder) => $builder->whereIn('category', $this->poiCategoriesForModes($modes)))
            ->selectRaw('category, count(*) as aggregate')
            ->groupBy('category')
            ->pluck('aggregate', 'category');

        foreach ((array) config('emf.poi_layers', []) as $layer => $category) {
            $counts[$layer] = (int) $poiCounts->get($category, 0);
        }

        $counts['alerts'] = $officer->hasPermission('alerts:read')
            ? Alert::query()
                ->where('state_code', $stateCode)
                ->whereIn('status', (array) config('emf.console.alert_active_statuses', []))
                ->when($modes !== [], fn (Builder $builder) => $builder->whereIn('mode', $modes))
                ->count()
            : 0;

        return $counts;
    }

    /**
     * @param  list<string>  $dutyPointIds
     * @return array<string, int>
     */
    private function activeAlertCounts(string $stateCode, array $dutyPointIds): array
    {
        if ($dutyPointIds === []) {
            return [];
        }

        return Alert::query()
            ->where('state_code', $stateCode)
            ->whereIn('duty_point_id', $dutyPointIds)
            ->whereIn('status', (array) config('emf.console.alert_active_statuses', []))
            ->selectRaw('duty_point_id, count(*) as aggregate')
            ->groupBy('duty_point_id')
            ->pluck('aggregate', 'duty_point_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * @return array{minLatitude: float, minLongitude: float, maxLatitude: float, maxLongitude: float}|null
     */
    private function stateBounds(string $stateCode): ?array
    {
        $coordinates = new Collection;

        DutyPoint::query()
            ->where('state_code', $stateCode)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get(['latitude', 'longitude'])
            ->each(fn (DutyPoint $point) => $coordinates->push([
                'latitude' => (float) $point->latitude,
                'longitude' => (float) $point->longitude,
            ]));

        Poi::query()
            ->where('state_code', $stateCode)
            ->where('is_active', true)
            ->get(['latitude', 'longitude'])
            ->each(fn (Poi $poi) => $coordinates->push([
                'latitude' => (float) $poi->latitude,
                'longitude' => (float) $poi->longitude,
            ]));

        if ($coordinates->isEmpty()) {
            return null;
        }

        return [
            'minLatitude' => round((float) $coordinates->min('latitude'), 6),
            'minLongitude' => round((float) $coordinates->min('longitude'), 6),
            'maxLatitude' => round((float) $coordinates->max('latitude'), 6),
            'maxLongitude' => round((float) $coordinates->max('longitude'), 6),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function layerCatalog(): array
    {
        return collect((array) config('emf.map_layers', []))
            ->map(fn (array $layer, string $key): array => [
                'key' => $key,
                'label' => $layer['label'] ?? $key,
                'mode' => $layer['mode'] ?? null,
                'enabled' => true,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, string>>
     */
    private function modes(): array
    {
        return collect((array) config('emf.modes', []))
            ->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, string>>
     */
    private function alertSeverities(): array
    {
        return collect((array) config('emf.alert_severities', []))
            ->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function requestedLayers(?string $raw): array
    {
        /** @var array<string, array<string, mixed>> $catalog */
        $catalog = (array) config('emf.map_layers', []);
        $allowed = array_keys($catalog);

        if ($raw === null || trim($raw) === '') {
            return $allowed;
        }

        $layers = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)))));

        $unknown = array_values(array_diff($layers, $allowed));

        if ($unknown !== []) {
            throw NpisApiException::validation('Unknown map layer.', [
                'layers' => implode(',', $unknown),
                'allowed' => implode(',', $allowed),
            ]);
        }

        return $layers;
    }

    /**
     * @return list<string>
     */
    private function requestedModes(?string $raw): array
    {
        /** @var array<string, string> $catalog */
        $catalog = (array) config('emf.modes', []);
        $allowed = array_keys($catalog);

        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $modes = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)))));

        $unknown = array_values(array_diff($modes, $allowed));

        if ($unknown !== []) {
            throw NpisApiException::validation('Unknown transport mode.', [
                'modes' => implode(',', $unknown),
                'allowed' => implode(',', $allowed),
            ]);
        }

        return $modes;
    }

    /**
     * @return array{minLatitude: float, minLongitude: float, maxLatitude: float, maxLongitude: float}|null
     */
    private function parseBbox(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $parts = array_map('trim', explode(',', $raw));

        if (count($parts) !== 4) {
            throw NpisApiException::validation('The bbox must contain four comma separated coordinates.');
        }

        [$minLongitude, $minLatitude, $maxLongitude, $maxLatitude] = array_map('floatval', $parts);

        if ($minLongitude >= $maxLongitude || $minLatitude >= $maxLatitude) {
            throw NpisApiException::validation('The bbox coordinates are not a valid viewport.');
        }

        return [
            'minLatitude' => $minLatitude,
            'minLongitude' => $minLongitude,
            'maxLatitude' => $maxLatitude,
            'maxLongitude' => $maxLongitude,
        ];
    }

    /**
     * @param  list<string>  $modes
     * @return list<string>
     */
    private function dutyPointTypesForModes(array $modes): array
    {
        return collect((array) config('emf.duty_point_modes', []))
            ->filter(fn (?string $mode, string $type): bool => $mode !== null && in_array($mode, $modes, true))
            ->keys()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $modes
     * @return list<string>
     */
    private function poiCategoriesForModes(array $modes): array
    {
        return collect((array) config('emf.poi_category_modes', []))
            ->filter(fn (?string $mode): bool => $mode !== null && in_array($mode, $modes, true))
            ->keys()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $layers
     * @return list<string>
     */
    private function poiCategoriesForLayers(array $layers): array
    {
        return collect((array) config('emf.poi_layers', []))
            ->filter(fn (string $category, string $layer): bool => in_array($layer, $layers, true))
            ->values()
            ->all();
    }

    private function poiLayerForCategory(string $category): ?string
    {
        $layer = array_search($category, (array) config('emf.poi_layers', []), true);

        return $layer === false ? null : (string) $layer;
    }

    /**
     * @param  array<string, mixed>|null  $target
     * @return array<string, mixed>
     */
    private function result(string $type, string $id, string $title, ?string $subtitle, ?string $verdict, ?array $target): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'title' => $title,
            'subtitle' => $subtitle,
            'verdict' => $verdict,
            'mapTarget' => $target,
        ];
    }

    /**
     * @return array{latitude: float, longitude: float, zoom: int}|null
     */
    private function targetFromPoint(?DutyPoint $point, int $zoom): ?array
    {
        if ($point === null || $point->latitude === null || $point->longitude === null) {
            return null;
        }

        return [
            'latitude' => (float) $point->latitude,
            'longitude' => (float) $point->longitude,
            'zoom' => $zoom,
        ];
    }

    /**
     * @return array{latitude: float, longitude: float, zoom: int}|null
     */
    private function targetFromCoordinates(mixed $latitude, mixed $longitude, int $zoom): ?array
    {
        if ($latitude === null || $longitude === null) {
            return null;
        }

        return [
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'zoom' => $zoom,
        ];
    }

    private function severityFor(Alert $alert): string
    {
        if (is_string($alert->severity) && $alert->severity !== '') {
            return $alert->severity;
        }

        return (string) config("emf.alert_severity_by_type.{$alert->type}", 'normal');
    }
}
