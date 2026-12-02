<?php

namespace Tests\Feature\Emf;

use App\Contracts\NpisCloudStorage;
use App\Models\Emf\DutyPoint;
use App\Models\Emf\Lga;
use App\Models\Emf\Officer;
use App\Models\Emf\State;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\Npis\FakeNpisCloudStorage;
use Tests\TestCase;

abstract class EmfApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected Officer $officer;

    protected Officer $responder;

    protected string $token;

    protected FakeNpisCloudStorage $cloud;

    protected function setUp(): void
    {
        parent::setUp();

        State::query()->create(['code' => 'LA', 'name' => 'Lagos', 'sort_order' => 1]);
        Lga::query()->create(['id' => 'lga_test', 'state_code' => 'LA', 'name' => 'Eti-Osa']);
        DutyPoint::query()->create([
            'id' => 'dp_test',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'name' => 'Lekki Test Checkpoint',
            'type' => 'motor_park',
            'address' => 'Lekki, Lagos',
            'latitude' => 6.4478,
            'longitude' => 3.4723,
            'shift_start' => '06:00',
            'shift_end' => '18:00',
            'officers_count' => 4,
            'grants_count' => 1,
            'status' => 'active',
        ]);

        $this->officer = $this->makeOfficer('off_test', 'NPF-1001', 'Adaemu Test Officer', 'ada@test.local', 'state_commander', 'dp_test');
        $this->responder = $this->makeOfficer('off_responder', 'NPF-1002', 'Grace Test Responder', 'grace@test.local', 'duty_officer', 'dp_test');

        $this->cloud = new FakeNpisCloudStorage;
        $this->app->instance(NpisCloudStorage::class, $this->cloud);

        $response = $this->postJson('/api/v1/manifest-checker/auth/login', [
            'serviceNumber' => 'NPF-1001',
            'password' => 'Password@123',
        ])->assertOk();

        $this->token = (string) $response->json('data.token');
        $this->withHeader('Authorization', 'Bearer '.$this->token);
    }

    protected function makeOfficer(string $id, string $service, string $name, string $email, string $role, ?string $point): Officer
    {
        return Officer::query()->create([
            'id' => $id,
            'service_number' => $service,
            'rank' => 'Superintendent',
            'full_name' => $name,
            'email' => $email,
            'phone' => '+2348000000000',
            'unit' => 'Manifest Enforcement',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'duty_point_id' => $point,
            'role' => $role,
            'status' => 'on_duty',
            'language' => 'en',
            'password_hash' => Hash::make('Password@123'),
            'watchlist_edit_code_hash' => Hash::make('123456'),
            'last_active_at' => now(),
            'checks_today' => 0,
        ]);
    }

    /**
     * Seed a road manifest (tvm-backend `manifests` + `trips` + `vehicles`)
     * and return the trip uuid used as the manifest code.
     */
    protected function makeRoadManifest(string $plate): string
    {
        $now = now();

        $zoneId = DB::table('zones')->insertGetId(['name' => 'South West']);
        $stateId = DB::table('states')->insertGetId(['name' => 'Lagos', 'zone_id' => $zoneId, 'created_at' => $now, 'updated_at' => $now]);
        $regionId = DB::table('route_regions')->insertGetId(['name' => 'South West', 'created_at' => $now, 'updated_at' => $now]);

        $departureId = DB::table('route_subregions')->insertGetId([
            'state_id' => $stateId,
            'region_id' => $regionId,
            'name' => 'Ikeja',
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $destinationId = DB::table('route_subregions')->insertGetId([
            'state_id' => $stateId,
            'region_id' => $regionId,
            'name' => 'Utako',
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $driverId = User::factory()->create(['first_name' => 'Sunday', 'last_name' => 'Pepple'])->id;

        $companyId = DB::table('transit_companies')->insertGetId([
            'user_id' => $driverId,
            'name' => 'ABC Transport',
            'type' => 'bus',
            'phone' => '+2348000000000',
            'union_states_chapter' => $stateId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $brandId = DB::table('vehicle_brands')->insertGetId(['name' => 'Toyota', 'created_at' => $now, 'updated_at' => $now]);

        $vehicleId = DB::table('vehicles')->insertGetId([
            'name' => 'Toyota Hiace',
            'company_id' => $companyId,
            'brand_id' => $brandId,
            'user_id' => $driverId,
            'plate_no' => $plate,
            'color' => 'White',
            'model' => 'Hiace',
            'seats' => json_encode([]),
            'capacity' => '14',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $uuid = 'TRP-'.strtoupper(Str::random(10));

        $tripId = DB::table('trips')->insertGetId([
            'uuid' => $uuid,
            'user_id' => $driverId,
            'vehicle_id' => $vehicleId,
            'transit_company_id' => $companyId,
            'departure' => $departureId,
            'destination' => $destinationId,
            'price' => 5000,
            'bus_type' => 'bus',
            'bus_stops' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('manifests')->insert([
            'trip_id' => $tripId,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $uuid;
    }

    /**
     * @param  list<array{name: string, seat: string, gender?: string, phone?: string}>  $passengers
     */
    protected function addRoadPassengers(string $tripUuid, array $passengers): void
    {
        $bookingId = DB::table('trip_bookings')->insertGetId([
            'booking_id' => 'BK-'.Str::upper(Str::random(10)),
            'trip_id' => $tripUuid,
            'user_id' => User::query()->value('id'),
            'payment_status' => 1,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($passengers as $passenger) {
            DB::table('trip_booking_passengers')->insert([
                'trip_booking_id' => $bookingId,
                'name' => $passenger['name'],
                'email' => Str::slug($passenger['name']).'@field.test',
                'phone_number' => $passenger['phone'] ?? '+2348000000000',
                'gender' => $passenger['gender'] ?? 'female',
                'selected_seat' => $passenger['seat'],
                'on_seat' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
