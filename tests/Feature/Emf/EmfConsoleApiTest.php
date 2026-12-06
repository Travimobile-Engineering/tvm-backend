<?php

namespace Tests\Feature\Emf;

use App\Models\Emf\Alert;
use App\Models\Emf\Incident;
use App\Models\Emf\Manifest;
use App\Models\Emf\Poi;

class EmfConsoleApiTest extends EmfApiTestCase
{
    public function test_console_bootstrap_map_features_and_search(): void
    {
        Poi::query()->create([
            'id' => 'poi_test_transport',
            'category' => 'transport_company',
            'name' => 'Eagle Transport Company',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'latitude' => 6.4478,
            'longitude' => 3.4723,
            'address' => 'Lekki, Lagos',
            'source' => 'seed',
            'source_ref' => 'poi_test_transport',
            'is_active' => true,
        ]);

        $bootstrap = $this->getJson('/api/v1/manifest-checker/console/bootstrap')
            ->assertOk()
            ->assertJsonStructure(['data' => ['map' => ['styles', 'baseLayers', 'layerCounts'], 'layers', 'modes', 'stream']])
            ->json('data');

        $this->assertSame('light', $bootstrap['map']['styles'][0]['key']);
        $this->assertArrayHasKey('duty_points', $bootstrap['map']['layerCounts']);

        $this->getJson('/api/v1/manifest-checker/console/map/features?modes=road&layers=duty_points,transport_companies')
            ->assertOk()
            ->assertJsonPath('data.type', 'FeatureCollection')
            ->assertJsonStructure(['data' => ['features', 'meta' => ['counts', 'inView', 'modes']]]);

        $this->getJson('/api/v1/manifest-checker/console/search?q=Lekki')
            ->assertOk()
            ->assertJsonStructure(['data' => ['query', 'total', 'groups']]);
    }

    public function test_alert_panel_counts_read_state_locate_and_mark_all_read(): void
    {
        $first = Alert::query()->create([
            'id' => 'al_console_1',
            'alert_number' => 'AL-26-91001',
            'type' => 'critical',
            'severity' => 'critical',
            'title' => 'Officer panic button',
            'summary' => 'Officer panic button at Mile 3.',
            'manifest_id' => null,
            'duty_point_id' => 'dp_test',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'latitude' => 6.4478,
            'longitude' => 3.4723,
            'mode' => 'road',
            'route' => 'Mile 3 Checkpoint',
            'status' => 'open',
            'sla_seconds' => 120,
            'detected_at' => now()->subMinutes(2),
            'verified_at' => now(),
        ]);

        Alert::query()->create([
            'id' => 'al_console_2',
            'alert_number' => 'AL-26-91002',
            'type' => 'flagged',
            'severity' => 'high',
            'title' => 'Watchlist passenger',
            'summary' => 'Passenger matched watchlist.',
            'manifest_id' => null,
            'duty_point_id' => 'dp_test',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'latitude' => 6.4479,
            'longitude' => 3.4724,
            'mode' => 'road',
            'route' => 'Mile 3 Checkpoint',
            'status' => 'open',
            'sla_seconds' => 120,
            'detected_at' => now()->subMinutes(5),
            'verified_at' => now(),
        ]);

        Incident::query()->create([
            'id' => 'inc_console_1',
            'incident_number' => 'INC-26-99001',
            'title' => 'Active incident',
            'type' => 'watchlist_hit',
            'severity' => 'high',
            'status' => 'assigned',
            'summary' => 'Active incident',
            'location' => 'Lekki Test Checkpoint',
            'duty_point_id' => 'dp_test',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'reported_at' => now(),
            'occurred_at' => now(),
            'gps_latitude' => 6.4478,
            'gps_longitude' => 3.4723,
        ]);

        $panel = $this->getJson('/api/v1/manifest-checker/alerts?severity=critical&pageSize=25')
            ->assertOk()
            ->assertJsonPath('data.tabs.alerts', 2)
            ->assertJsonPath('data.tabs.incidents', 1)
            ->assertJsonPath('data.counts.critical', 1)
            ->assertJsonPath('data.data.0.latitude', 6.4478)
            ->json('data');

        $this->assertFalse($panel['data'][0]['read']);
        $this->assertNotEmpty($panel['data'][0]['location']);

        $this->getJson('/api/v1/manifest-checker/alerts/'.$first->id)
            ->assertOk()
            ->assertJsonPath('data.latitude', 6.4478)
            ->assertJsonPath('data.read', false);

        $this->postJson('/api/v1/manifest-checker/alerts/'.$first->id.'/read')
            ->assertOk()
            ->assertJsonPath('data.read', true);

        $this->postJson('/api/v1/manifest-checker/alerts/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked', fn ($value) => is_int($value) && $value >= 1);

        $this->getJson('/api/v1/manifest-checker/incidents?period=24h')
            ->assertOk()
            ->assertJsonPath('data.counts.active', 1)
            ->assertJsonPath('data.data.0.latitude', 6.4478);
    }

    public function test_manifest_submission_analytics_returns_trend_modes_and_recent(): void
    {
        $this->makeManifest('mf_console_road', 'road', 'AKW 900 AA', now());
        $this->makeManifest('mf_console_air', 'air', null, now()->subDay());
        $this->makeManifest('mf_console_old', 'road', 'AKW 901 AA', now()->subDays(10));

        $analytics = $this->getJson('/api/v1/manifest-checker/analytics/manifests?period=7d')
            ->assertOk()
            ->assertJsonStructure(['data' => ['range', 'comparison', 'totals', 'byMode', 'trend', 'recentSubmissions']])
            ->json('data');

        $this->assertSame('Last 7 days', $analytics['range']['label']);
        $this->assertCount(5, $analytics['byMode']);
        $this->assertGreaterThanOrEqual(2, $analytics['totals']['manifests']);
        $this->assertNotEmpty($analytics['recentSubmissions']);
        $this->assertSame('road', $analytics['byMode'][0]['mode']);
    }

    private function makeManifest(string $id, string $mode, ?string $plate, \DateTimeInterface $createdAt): Manifest
    {
        $manifest = Manifest::query()->create([
            'id' => $id,
            'manifest_number' => 'MF-26-'.strtoupper(substr(md5($id), 0, 5)),
            'mode' => $mode,
            'operator' => 'Test Operator',
            'vehicle_registration' => $plate,
            'driver_name' => 'Test Driver',
            'route_origin' => 'Lagos',
            'route_destination' => 'Abuja',
            'seats' => 14,
            'passenger_count' => 2,
            'checked_count' => 0,
            'duty_point_id' => 'dp_test',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'verdict' => 'unverified',
            'arrival_status' => 'scheduled',
            'departed_at' => $createdAt,
            'expected_arrival_at' => $createdAt,
            'source' => 'operator_api',
        ]);

        $manifest->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $manifest;
    }
}
