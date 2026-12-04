<?php

namespace Tests\Feature\Emf;

use App\Models\Emf\DutyPointFacility;
use App\Models\Emf\Manifest;
use App\Models\Emf\ManifestPassenger;
use App\Services\Emf\TotpService;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class EmfFieldWorkflowTest extends EmfApiTestCase
{
    public function test_officer_can_sign_in_with_email_and_legacy_service_number(): void
    {
        $this->postJson('/api/v1/manifest-checker/auth/login', [
            'email' => 'ada@test.local',
            'password' => 'Password@123',
        ])->assertOk()
            ->assertJsonPath('data.officer.email', 'ada@test.local')
            ->assertJsonPath('data.officer.serviceNumber', 'NPF-1001')
            ->assertJsonPath('data.officer.accountType', 'road');

        $this->postJson('/api/v1/manifest-checker/auth/login', [
            'serviceNumber' => 'NPF-1001',
            'password' => 'Password@123',
        ])->assertOk();
    }

    public function test_two_factor_challenge_can_be_verified_with_authenticator_or_backup_code(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $security = $this->putJson('/api/v1/manifest-checker/field/profile/security', [
            'twoFactorEnabled' => true,
            'generateBackupCodes' => true,
        ])->assertOk()->json('data');

        $secret = $security['twoFactorSetup']['secret'];
        $backupCode = $security['backupCodes'][0];

        $challenge = $this->postJson('/api/v1/manifest-checker/auth/login', [
            'email' => 'ada@test.local',
            'password' => 'Password@123',
        ])->assertOk()
            ->assertJsonPath('data.twoFactorRequired', true)
            ->json('data');

        $code = $this->totpCode($secret);

        $verified = $this->postJson('/api/v1/manifest-checker/auth/two-factor/verify', [
            'challengeToken' => $challenge['challengeToken'],
            'code' => $code,
        ])->assertOk()->json('data');

        $this->withHeader('Authorization', 'Bearer '.$verified['token'])
            ->getJson('/api/v1/manifest-checker/auth/me')
            ->assertOk();

        $secondChallenge = $this->postJson('/api/v1/manifest-checker/auth/login', [
            'email' => 'ada@test.local',
            'password' => 'Password@123',
        ])->assertOk()->json('data');

        $this->postJson('/api/v1/manifest-checker/auth/two-factor/verify', [
            'challengeToken' => $secondChallenge['challengeToken'],
            'code' => $backupCode,
        ])->assertOk();
    }

    public function test_two_factor_setup_backup_codes_and_disable_flow(): void
    {
        $this->getJson('/api/v1/manifest-checker/field/profile/security/two-factor')
            ->assertOk()
            ->assertJsonPath('data.enabled', false);

        $setup = $this->postJson('/api/v1/manifest-checker/field/profile/security/two-factor/setup')
            ->assertCreated()
            ->assertJsonStructure(['data' => ['secret', 'otpauthUrl', 'backupCodes']])
            ->json('data');

        $this->assertCount(8, $setup['backupCodes']);

        $this->postJson('/api/v1/manifest-checker/field/profile/security/two-factor/confirm', [
            'code' => $this->totpCode($setup['secret']),
        ])->assertOk()
            ->assertJsonPath('data.enabled', true);

        $this->postJson('/api/v1/manifest-checker/field/profile/security/two-factor/backup-codes')
            ->assertOk()
            ->assertJsonPath('data.backupCodesRemaining', 8);

        $this->deleteJson('/api/v1/manifest-checker/field/profile/security/two-factor')
            ->assertOk()
            ->assertJsonPath('data.enabled', false);
    }

    public function test_id_photo_request_accepts_uploaded_photo_and_approval_uses_it(): void
    {
        $request = $this->post('/api/v1/manifest-checker/field/profile/id-photo-request', [
            'reason' => 'Please replace my ID photo.',
            'photo' => UploadedFile::fake()->image('replacement-id.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data');

        $this->assertStringStartsWith('https://cdn.npis.test/', (string) ($request['payload']['proposedPhotoUrl'] ?? ''));

        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/v1/manifest-checker/account-requests/'.$request['requestId'].'/approve', [
                'note' => 'Photo approved.',
            ])->assertOk();

        $this->assertSame($request['payload']['proposedPhotoUrl'], $this->officer->fresh()->photo_url);
    }

    public function test_manifests_return_stable_passenger_ids_actions_and_full_nin_record(): void
    {
        $manifest = $this->makeManifest('mf_passenger_rows', 'PHC 900 ZZ', [
            ['name' => 'Chiamaka Okafor', 'seat' => '03', 'verdict' => 'mismatch'],
        ]);

        $this->getJson('/api/v1/manifest-checker/field/manifests/'.$manifest->id)
            ->assertOk()
            ->assertJsonPath('data.passengers.0.passengerId', 'pax_mf_passenger_rows_0')
            ->assertJsonPath('data.passengers.0.actions.0', 'resolve')
            ->assertJsonPath('data.passengers.0.identity.ninRecord.name', 'Chiamaka Okafor')
            ->assertJsonStructure(['data' => ['passengers' => [[
                'passengerId', 'seat', 'fullName', 'status', 'actions', 'identity' => ['manifestRecord', 'ninRecord', 'matches'],
            ]]]]);

        $this->getJson('/api/v1/manifest-checker/field/manifests/'.$manifest->id.'/passengers')
            ->assertOk()
            ->assertJsonPath('data.data.0.passengerId', 'pax_mf_passenger_rows_0')
            ->assertJsonPath('data.counts.all', 1);
    }

    public function test_evidence_can_be_uploaded_directly(): void
    {
        $response = $this->post('/api/v1/manifest-checker/field/media/upload', [
            'file' => UploadedFile::fake()->image('checkpoint.jpg'),
            'type' => 'photo',
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.type', 'photo')
            ->assertJsonStructure(['data' => ['fileUrl', 'fileSize', 'mimeType', 'fileName', 'evidence']]);

        $this->assertStringStartsWith('https://cdn.npis.test/', (string) $response->json('data.fileUrl'));
    }

    public function test_biometric_device_registration_verification_and_session_renewal(): void
    {
        $this->putJson('/api/v1/manifest-checker/field/profile/security', [
            'biometricEnabled' => true,
        ])->assertOk();

        $registered = $this->postJson('/api/v1/manifest-checker/auth/devices/register', [
            'deviceName' => 'Tecno Spark 10',
            'platform' => 'android',
        ])->assertOk()->json('data');

        $this->postJson('/api/v1/manifest-checker/auth/devices/verify', [
            'deviceId' => $registered['device']['deviceId'],
            'deviceToken' => $registered['deviceToken'],
        ])->assertOk()
            ->assertJsonPath('data.verified', true);

        $this->postJson('/api/v1/manifest-checker/auth/session/renew', [
            'deviceId' => $registered['device']['deviceId'],
            'deviceToken' => $registered['deviceToken'],
        ])->assertOk()
            ->assertJsonStructure(['data' => ['token', 'expiresAt', 'deviceToken']]);
    }

    public function test_account_deactivation_and_id_photo_requests_can_be_tracked_and_approved(): void
    {
        $target = $this->makeOfficer('off_target', 'NPF-4001', 'Target Officer', 'target@test.local', 'duty_officer', 'dp_test');
        $targetToken = (string) $this->postJson('/api/v1/manifest-checker/auth/login', [
            'email' => 'target@test.local',
            'password' => 'Password@123',
        ])->assertOk()->json('data.token');

        $request = $this->withHeader('Authorization', 'Bearer '.$targetToken)
            ->postJson('/api/v1/manifest-checker/field/profile/deactivation-request', [
                'reason' => 'Leaving the command next month.',
            ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data');

        $this->withHeader('Authorization', 'Bearer '.$targetToken)
            ->getJson('/api/v1/manifest-checker/field/profile/requests?type=deactivation')
            ->assertOk()
            ->assertJsonPath('data.data.0.requestId', $request['requestId']);

        $this->withHeader('Authorization', 'Bearer '.$targetToken)
            ->getJson('/api/v1/manifest-checker/field/profile/deactivation-request')
            ->assertOk()
            ->assertJsonPath('data.requestId', $request['requestId'])
            ->assertJsonPath('data.status', 'pending');

        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/v1/manifest-checker/account-requests/'.$request['requestId'].'/approve', [
                'note' => 'Approved by the state command.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame('deactivated', $target->fresh()->status);

        $this->postJson('/api/v1/manifest-checker/auth/login', [
            'email' => 'target@test.local',
            'password' => 'Password@123',
        ])->assertForbidden()
            ->assertJsonPath('data.code', 'ACCOUNT_DEACTIVATED');

        $photoRequest = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/v1/manifest-checker/field/profile/id-photo-request', [
                'reason' => 'My ID photo is old.',
            ])->assertCreated()->json('data');

        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/v1/manifest-checker/account-requests/'.$photoRequest['requestId'].'/approve', [
                'photoUrl' => 'https://cdn.example.test/new-id-photo.jpg',
            ])->assertOk();

        $this->assertSame('https://cdn.example.test/new-id-photo.jpg', $this->officer->fresh()->photo_url);
    }

    public function test_officer_can_update_phone_directly_and_manage_passkey_options(): void
    {
        $this->putJson('/api/v1/manifest-checker/field/profile/phone', [
            'phone' => '+2348039999999',
        ])->assertOk()
            ->assertJsonPath('data.phone', '+2348039999999');

        $options = $this->postJson('/api/v1/manifest-checker/auth/passkeys/register/options')
            ->assertOk()
            ->assertJsonStructure(['data' => ['challenge', 'publicKey' => ['challenge', 'rp', 'user', 'pubKeyCredParams']]])
            ->json('data');

        $this->assertSame($options['challenge'], $options['publicKey']['challenge']);

        $this->getJson('/api/v1/manifest-checker/auth/passkeys')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $this->postJson('/api/v1/manifest-checker/auth/passkeys/options', [
            'email' => 'ada@test.local',
        ])->assertOk()
            ->assertJsonStructure(['data' => ['challenge', 'publicKey' => ['rpId', 'allowCredentials']]]);
    }

    public function test_vehicle_wide_priority_alert_and_critical_report_auto_hold(): void
    {
        $manifest = $this->makeManifest('mf_vehicle_alert', 'AKW 111 AA', [
            ['name' => 'Emeka Nwosu', 'seat' => '01'],
        ]);

        $workspace = $this->postJson('/api/v1/manifest-checker/field/manifests/'.$manifest->id.'/checks')
            ->assertCreated()->json('data');
        $checkId = $workspace['checkId'];

        $this->post('/api/v1/manifest-checker/field/checks/'.$checkId.'/priority-alert', [
            'category' => 'security_threat_distress',
            'severity' => 'critical',
            'actionTaken' => 'vehicle_detained',
            'note' => 'Vehicle-wide security threat at the checkpoint.',
            'checkpoint' => 'Lekki Test Checkpoint',
            'vehicleType' => 'Toyota Hiace',
            'subjectName' => 'Unidentified male',
            'occurredAt' => '2026-11-28T13:52:00+01:00',
            'evidenceFiles' => [UploadedFile::fake()->image('scene.jpg')],
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.scope', 'vehicle')
            ->assertJsonPath('data.hold.held', true)
            ->assertJsonPath('data.check.status', 'on_hold')
            ->assertJsonPath('data.evidenceCount', 1)
            ->assertJsonPath('data.checkpoint', 'Lekki Test Checkpoint')
            ->assertJsonPath('data.occurredAt', Carbon::parse('2026-11-28T13:52:00+01:00')->toIso8601String());

        $second = $this->makeManifest('mf_report_hold', 'AKW 222 BB', [
            ['name' => 'Ngozi Eze', 'seat' => '02'],
        ]);
        $secondCheck = $this->postJson('/api/v1/manifest-checker/field/manifests/'.$second->id.'/checks')
            ->assertCreated()->json('data');

        $report = $this->postJson('/api/v1/manifest-checker/field/reports', [
            'category' => 'security_threat_distress',
            'severity' => 'critical',
            'note' => 'Critical security threat reported for the whole vehicle.',
            'manifestId' => $second->id,
            'linkedVehicle' => 'AKW 222 BB',
            'vehicleType' => 'Toyota Hiace',
            'subjectName' => 'Unidentified male',
            'checkpoint' => 'Lekki Test Checkpoint',
            'occurredAt' => '2026-11-28T13:52:00+01:00',
        ])->assertCreated()
            ->assertJsonPath('data.scope', 'vehicle')
            ->assertJsonPath('data.hold.held', true)
            ->json('data');

        $this->assertNotEmpty($report['alertId']);
        $this->assertSame('Toyota Hiace', $report['vehicleType']);
        $this->assertSame('Unidentified male', $report['subjectName']);
        $this->assertSame('Lekki Test Checkpoint', $report['checkpoint']);

        $this->getJson('/api/v1/manifest-checker/field/checks/'.$secondCheck['checkId'])
            ->assertOk()
            ->assertJsonPath('data.status', 'on_hold');
    }

    public function test_hotel_manifest_search_falls_back_to_hotel_management_service(): void
    {
        config()->set('services.hotel_management.url', 'http://hotel-management.test/api');

        Http::fake([
            'hotel-management.test/api/hotel/internal/manifests/search*' => Http::response([
                'status' => true,
                'message' => 'Manifest found',
                'data' => [
                    'manifest' => [
                        'id' => 42,
                        'manifestNumber' => 'MNF-301126-001',
                        'hotelName' => 'Presidential Hotel',
                        'hotelAddress' => '14 Aba Road, GRA Phase 2',
                        'category' => '3-star hotel',
                        'totalGuests' => 2,
                    ],
                    'guests' => [
                        ['id' => 1, 'fullName' => 'Chiamaka Okafor', 'room' => '214', 'checkInAt' => '2026-11-30', 'checkOutAt' => '2026-12-02'],
                        ['id' => 2, 'fullName' => 'Ngozi Eze', 'room' => '215', 'checkInAt' => '2026-12-01', 'checkOutAt' => '2026-12-03'],
                    ],
                ],
            ], 200),
        ]);

        $this->getJson('/api/v1/manifest-checker/field/search?q=MNF-301126-001&type=hotel')
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.manifest.manifestNumber', 'MNF-301126-001')
            ->assertJsonPath('data.manifest.mode', 'hospitality')
            ->assertJsonPath('data.manifest.property.name', 'Presidential Hotel')
            ->assertJsonPath('data.manifest.passengerCount', 2)
            ->assertJsonPath('data.manifest.passengers.0.room', '214')
            ->assertJsonPath('data.latestCheck', null);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/hotel/internal/manifests/search')
            && $request['manifestNo'] === 'MNF-301126-001');
    }

    public function test_hotel_manifest_search_falls_back_nationally_when_outside_officer_state(): void
    {
        config()->set('services.hotel_management.url', 'http://hotel-management.test/api');

        Http::fake(function ($request) {
            if (($request['state'] ?? null) !== null) {
                return Http::response(['status' => false, 'message' => 'Manifest not found'], 404);
            }

            return Http::response([
                'status' => true,
                'message' => 'Manifest found',
                'data' => [
                    'manifest' => [
                        'id' => 87,
                        'manifestNumber' => 'MNF-021226-001',
                        'hotelName' => 'Unic Suites & Hotel',
                        'hotelAddress' => 'Owerri, Imo',
                        'category' => '3-star hotel',
                        'totalGuests' => 1,
                    ],
                    'guests' => [
                        ['id' => 1, 'fullName' => 'Guest One', 'room' => '101'],
                    ],
                ],
            ], 200);
        });

        $this->getJson('/api/v1/manifest-checker/field/search?q=MNF-021226-001&type=hotel')
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.manifest.manifestNumber', 'MNF-021226-001')
            ->assertJsonPath('data.manifest.property.name', 'Unic Suites & Hotel');

        Http::assertSentCount(2);
    }

    public function test_external_hotel_manifest_detail_resolves_htl_manifest_id(): void
    {
        config()->set('services.hotel_management.url', 'http://hotel-management.test/api');

        Http::fake([
            'hotel-management.test/api/hotel/internal/manifests/146*' => Http::response([
                'status' => true,
                'message' => 'Manifest found',
                'data' => [
                    'manifest' => [
                        'id' => 146,
                        'manifestNumber' => 'MNF-241126-001',
                        'hotelName' => 'Halijomak Apartments',
                        'hotelAddress' => 'Plot 818 rosemary Onoja crescent, jabi, Abuja',
                        'category' => '3',
                        'totalGuests' => 3,
                    ],
                    'guests' => [
                        ['id' => 333, 'fullName' => 'Ezege Obi', 'room' => 'Moonshine', 'checkInAt' => '2026-11-21', 'checkOutAt' => '2026-11-25', 'checkInTime' => '14:14', 'sex' => 'F', 'ninMasked' => '••••••••1234', 'phoneMasked' => '•••••••7890'],
                        ['id' => 334, 'fullName' => 'Goodness Obi', 'room' => 'One bedroom', 'checkInAt' => '2026-11-22', 'checkOutAt' => '2026-11-25', 'sex' => 'F', 'ninMasked' => '••••••••5566', 'phoneMasked' => '•••••••4321'],
                        ['id' => 335, 'fullName' => 'Olalekan Anjolaiya', 'room' => 'Ascension', 'checkInAt' => '2026-11-23', 'checkOutAt' => '2026-11-25'],
                    ],
                ],
            ], 200),
        ]);

        $this->getJson('/api/v1/manifest-checker/field/manifests/htl_146')
            ->assertOk()
            ->assertJsonPath('data.manifestId', 'htl_146')
            ->assertJsonPath('data.manifestNumber', 'MNF-241126-001')
            ->assertJsonPath('data.property.name', 'Halijomak Apartments')
            ->assertJsonCount(3, 'data.passengers');

        $this->getJson('/api/v1/manifest-checker/field/manifests/htl_146/passengers')
            ->assertOk()
            ->assertJsonPath('data.counts.all', 3)
            ->assertJsonPath('data.data.0.fullName', 'Ezege Obi');

        $this->getJson('/api/v1/manifest-checker/field/manifests/htl_146/guests')
            ->assertOk()
            ->assertJsonPath('data.counts.all', 3);
    }

    public function test_external_hotel_guest_check_can_be_started_and_acted_on(): void
    {
        config()->set('services.hotel_management.url', 'http://hotel-management.test/api');

        Http::fake([
            'hotel-management.test/api/hotel/internal/manifests/146*' => Http::response([
                'status' => true,
                'message' => 'Manifest found',
                'data' => [
                    'manifest' => [
                        'id' => 146,
                        'manifestNumber' => 'MNF-241126-001',
                        'hotelName' => 'Halijomak Apartments',
                        'hotelAddress' => 'Plot 818 rosemary Onoja crescent, jabi, Abuja',
                        'category' => '3',
                        'totalGuests' => 3,
                    ],
                    'guests' => [
                        ['id' => 333, 'fullName' => 'Ezege Obi', 'room' => 'Moonshine', 'checkInAt' => '2026-11-21', 'checkOutAt' => '2026-11-25', 'checkInTime' => '14:14', 'sex' => 'F', 'ninMasked' => '••••••••1234', 'phoneMasked' => '•••••••7890'],
                        ['id' => 334, 'fullName' => 'Goodness Obi', 'room' => 'One bedroom', 'checkInAt' => '2026-11-22', 'checkOutAt' => '2026-11-25', 'sex' => 'F', 'ninMasked' => '••••••••5566', 'phoneMasked' => '•••••••4321'],
                        ['id' => 335, 'fullName' => 'Olalekan Anjolaiya', 'room' => 'Ascension', 'checkInAt' => '2026-11-23', 'checkOutAt' => '2026-11-25'],
                    ],
                ],
            ], 200),
        ]);

        $check = $this->postJson('/api/v1/manifest-checker/field/manifests/htl_146/checks')
            ->assertCreated()
            ->assertJsonPath('data.manifest.manifestId', 'htl_146')
            ->assertJsonCount(3, 'data.seats')
            ->json('data');

        $this->assertStringStartsWith('fchk_', $check['checkId']);
        $checkId = $check['checkId'];

        $this->getJson('/api/v1/manifest-checker/field/manifests/htl_146')
            ->assertOk()
            ->assertJsonPath('data.latestCheck.checkId', $checkId);

        $this->getJson('/api/v1/manifest-checker/field/manifests/htl_146/guests?tab=all')
            ->assertOk()
            ->assertJsonPath('data.latestCheck.checkId', $checkId)
            ->assertJsonPath('data.passengers.0.checkInTime', '14:14')
            ->assertJsonPath('data.passengers.0.checkInAt', '2026-11-21T14:14:00')
            ->assertJsonPath('data.passengers.0.identity.matches.phone', true)
            ->assertJsonPath('data.passengers.0.identity.record.phoneMasked', '•••••••7890');

        $this->postJson('/api/v1/manifest-checker/field/checks/'.$checkId.'/seats/pax_htl_333/confirm')
            ->assertOk()
            ->assertJsonPath('data.seat.status', 'present');

        $flag = $this->postJson('/api/v1/manifest-checker/field/checks/'.$checkId.'/seats/pax_htl_334/flag', [
            'reason' => 'name_mismatch',
            'note' => 'Name does not match the booking.',
        ])->assertOk()
            ->assertJsonPath('data.seat.status', 'mismatch')
            ->json('data');

        $this->getJson('/api/v1/manifest-checker/field/alerts/'.$flag['alertId'])
            ->assertOk()
            ->assertJsonPath('data.hotel.name', 'Halijomak Apartments')
            ->assertJsonPath('data.passenger.fullName', 'Goodness Obi')
            ->assertJsonPath('data.passenger.room', 'One bedroom')
            ->assertJsonPath('data.passenger.ninMasked', '••••••••5566')
            ->assertJsonPath('data.room', 'One bedroom')
            ->assertJsonPath('data.roomNumber', 'One bedroom')
            ->assertJsonPath('data.ninMasked', '••••••••5566')
            ->assertJsonPath('data.subject.fullName', 'Goodness Obi')
            ->assertJsonPath('data.subject.room', 'One bedroom')
            ->assertJsonStructure(['data' => ['detectedAt', 'raisedAt', 'hotel', 'passenger', 'subject']]);

        $this->postJson('/api/v1/manifest-checker/field/checks/'.$checkId.'/seats/pax_htl_335/escalate', [
            'category' => 'suspected_impersonation',
            'actionTaken' => 'subject_isolated',
            'note' => 'Guest could not produce identification.',
        ])->assertOk()
            ->assertJsonPath('data.check.status', 'on_hold');

        $this->postJson('/api/v1/manifest-checker/field/checks/'.$checkId.'/seats/pax_htl_333/reveal', [
            'fields' => ['nin', 'phone'],
            'reason' => 'Cross-check against NIN record.',
        ])->assertOk();
    }

    public function test_hotel_report_returns_manifest_property_room_and_consistent_status(): void
    {
        config()->set('services.hotel_management.url', 'http://hotel-management.test/api');

        Http::fake([
            'hotel-management.test/api/hotel/internal/manifests/146*' => Http::response([
                'status' => true,
                'message' => 'Manifest found',
                'data' => [
                    'manifest' => [
                        'id' => 146,
                        'manifestNumber' => 'MNF-241126-001',
                        'hotelName' => 'Halijomak Apartments',
                        'hotelAddress' => 'Plot 818 rosemary Onoja crescent, jabi, Abuja',
                        'category' => '3',
                        'totalGuests' => 3,
                    ],
                    'guests' => [
                        ['id' => 333, 'fullName' => 'Ezege Obi', 'room' => 'Moonshine'],
                    ],
                ],
            ], 200),
        ]);

        $report = $this->postJson('/api/v1/manifest-checker/field/reports', [
            'category' => 'document_nin_fraud',
            'severity' => 'high',
            'manifestId' => 'htl_146',
            'room' => 'Moonshine',
            'note' => 'Guest documentation could not be verified at the front desk.',
        ])->assertCreated()
            ->assertJsonPath('data.manifest.manifestId', 'htl_146')
            ->assertJsonPath('data.manifest.mode', 'hospitality')
            ->assertJsonPath('data.propertyName', 'Halijomak Apartments')
            ->assertJsonPath('data.room', 'Moonshine')
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.reportState', 'open')
            ->json('data');

        $this->assertNotNull($report['signedAt']);
        $this->assertNotNull($report['signedBy']);

        $this->getJson('/api/v1/manifest-checker/field/reports/'.$report['reportId'])
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.propertyName', 'Halijomak Apartments')
            ->assertJsonPath('data.room', 'Moonshine')
            ->assertJsonPath('data.manifest.manifestId', 'htl_146');

        $this->getJson('/api/v1/manifest-checker/field/reports?tab=open')
            ->assertOk()
            ->assertJsonPath('data.data.0.status', 'acknowledged');
    }

    public function test_report_meta_exposes_all_road_categories_and_hotel_workflows(): void
    {
        Http::fake();

        $meta = $this->getJson('/api/v1/manifest-checker/field/reports/meta')
            ->assertOk()
            ->json('data');

        $keys = array_column($meta['incidentCategories'], 'key');
        $this->assertContains('overloading_unmanifested', $keys);
        $this->assertContains('vehicle_evaded_stop', $keys);
        $this->assertContains('security_threat_distress', $keys);

        $escalationKeys = array_column($meta['escalationTypes'], 'key');
        $this->assertContains('watchlist_hit', $escalationKeys);
        $this->assertContains('suspected_impersonation', $escalationKeys);
        $this->assertContains('trafficking', $escalationKeys);
        $this->assertContains('refusal', $escalationKeys);
        $this->assertContains('kidnapping', $escalationKeys);
        $this->assertContains('contraband', $escalationKeys);

        $flagKeys = array_column($meta['flagReasons'], 'key');
        $this->assertContains('name_mismatch', $flagKeys);
        $this->assertContains('photo_mismatch', $flagKeys);

        $actionKeys = array_column($meta['escalationActions'], 'key');
        $this->assertContains('held_at_front_desk', $actionKeys);
        $this->assertContains('guest_isolated', $actionKeys);
        $this->assertContains('guest_left_hotel', $actionKeys);

        $hotel = $this->makeManifest('mf_hotel_001', 'MNF-300326-002', [
            ['name' => 'Chiamaka Okafor', 'seat' => '214'],
        ], 'arrived', [
            'mode' => 'hospitality',
            'operator' => 'Presidential Hotel',
            'route_origin' => '14 Aba Road, GRA Phase 2',
            'property_type' => '3-star hotel',
            'seats' => 28,
            'passenger_count' => 42,
        ]);

        ManifestPassenger::query()->where('manifest_id', $hotel->id)->update([
            'room' => '214',
            'check_in_at' => now()->subHour(),
        ]);

        $hotels = $this->getJson('/api/v1/manifest-checker/field/hotels')
            ->assertOk()
            ->json('data.data');

        $this->assertCount(1, $hotels);
        $hotelId = $hotels[0]['hotelId'];

        $this->getJson('/api/v1/manifest-checker/field/hotels/'.$hotelId.'/manifests?range=30d')
            ->assertOk()
            ->assertJsonPath('data.data.0.manifestNumber', 'MNF-300326-002');

        $this->getJson('/api/v1/manifest-checker/field/hotels/'.$hotelId.'/manifests/calendar?month='.now()->format('Y-m'))
            ->assertOk()
            ->assertJsonStructure(['data' => ['month', 'days']]);

        $this->getJson('/api/v1/manifest-checker/field/manifests/'.$hotel->id.'/guests')
            ->assertOk()
            ->assertJsonPath('data.counts.all', 1)
            ->assertJsonPath('data.data.0.room', '214');

        $this->getJson('/api/v1/manifest-checker/field/manifests/'.$hotel->id)
            ->assertOk()
            ->assertJsonPath('data.property.name', 'Presidential Hotel')
            ->assertJsonPath('data.passengers.0.room', '214')
            ->assertJsonPath('data.passengers.0.passengerId', 'pax_mf_hotel_001_0')
            ->assertJsonStructure(['data' => ['passengers' => [[
                'passengerId', 'actions', 'identity' => ['manifestRecord', 'ninRecord'],
            ]]]]);

        $this->getJson('/api/v1/manifest-checker/field/search?q=MNF-999999-001&type=hotel')
            ->assertOk()
            ->assertJsonPath('data.found', false)
            ->assertJsonPath('data.message', 'No NTEM guest manifest matches this ID tonight. Check the ID with the front desk, or report the hotel if it has guests but no manifest.');
    }

    public function test_hotels_assigned_to_a_duty_point_are_listed_before_any_manifest_exists(): void
    {
        Http::fake();

        DutyPointFacility::query()->create([
            'id' => 'fac_eko',
            'duty_point_id' => 'dp_test',
            'name' => 'Eko Hotel',
            'address' => 'Adetokunbo Ademola Street, Victoria Island',
            'status' => 'active',
            'metadata' => ['verified' => true],
        ]);

        DutyPointFacility::query()->create([
            'id' => 'fac_closed',
            'duty_point_id' => 'dp_test',
            'name' => 'Closed Hotel',
            'address' => 'Ikoyi',
            'status' => 'inactive',
        ]);

        $hotels = $this->getJson('/api/v1/manifest-checker/field/hotels')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $hotels['count']);
        $this->assertSame('Eko Hotel', $hotels['data'][0]['name']);
        $this->assertSame('Adetokunbo Ademola Street, Victoria Island', $hotels['data'][0]['address']);
        $this->assertSame(0, $hotels['data'][0]['manifestCount']);

        $this->getJson('/api/v1/manifest-checker/field/hotels/'.$hotels['data'][0]['hotelId'])
            ->assertOk()
            ->assertJsonPath('data.hotel.name', 'Eko Hotel')
            ->assertJsonPath('data.hotel.address', 'Adetokunbo Ademola Street, Victoria Island')
            ->assertJsonPath('data.recentManifests', []);
    }

    public function test_field_hotels_include_hotels_registered_with_the_hotel_service(): void
    {
        config()->set('services.hotel_management.url', 'http://hotel-management.test/api');

        Http::fake([
            'hotel-management.test/api/hotel/internal/hotels*' => Http::response([
                'status' => true,
                'data' => [
                    'data' => [[
                        'id' => 154,
                        'name' => 'Unic Suites & Hotel',
                        'address' => 'Plot 10 Orji Layout Owerri',
                        'category' => '3-star hotel',
                        'manifestCount' => 4,
                        'lastManifestAt' => '2026-12-04T00:20:00+01:00',
                    ]],
                    'count' => 1,
                ],
            ]),
        ]);

        $hotels = $this->getJson('/api/v1/manifest-checker/field/hotels')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $hotels['count']);

        $hotel = $hotels['data'][0];
        $this->assertSame('Unic Suites & Hotel', $hotel['name']);
        $this->assertSame('Plot 10 Orji Layout Owerri', $hotel['address']);
        $this->assertSame('3-star hotel', $hotel['category']);
        $this->assertSame(4, $hotel['manifestCount']);

        $this->getJson('/api/v1/manifest-checker/field/hotels/'.$hotel['hotelId'])
            ->assertOk()
            ->assertJsonPath('data.hotel.name', 'Unic Suites & Hotel')
            ->assertJsonPath('data.hotel.address', 'Plot 10 Orji Layout Owerri');
    }

    private function totpCode(string $secret): string
    {
        /** @var TotpService $totp */
        $totp = app(TotpService::class);

        $reflection = new \ReflectionClass($totp);
        $decode = $reflection->getMethod('base32Decode');
        $decode->setAccessible(true);
        $codeAt = $reflection->getMethod('codeAt');
        $codeAt->setAccessible(true);

        return $codeAt->invoke($totp, $decode->invoke($totp, $secret), (int) floor(time() / 30));
    }

    /**
     * @param  list<array<string, mixed>>  $passengers
     * @param  array<string, mixed>  $overrides
     */
    private function makeManifest(string $id, string $numberOrPlate, array $passengers, string $arrivalStatus = 'arrived', array $overrides = []): Manifest
    {
        $mode = (string) ($overrides['mode'] ?? 'road');
        $manifest = Manifest::query()->create(array_merge([
            'id' => $id,
            'manifest_number' => $mode === 'hospitality' ? $numberOrPlate : 'MF-26-'.strtoupper(substr(md5($id), 0, 5)),
            'mode' => $mode,
            'operator' => 'Toyota Hiace',
            'vehicle_registration' => $mode === 'road' ? $numberOrPlate : null,
            'driver_name' => 'Sunday Pepple',
            'route_origin' => 'Mile 3 Park, Lagos',
            'route_destination' => 'Utako, Abuja',
            'seats' => count($passengers),
            'passenger_count' => count($passengers),
            'checked_count' => 0,
            'duty_point_id' => 'dp_test',
            'state_code' => 'LA',
            'lga_id' => 'lga_test',
            'verdict' => 'unverified',
            'arrival_status' => $arrivalStatus,
            'departed_at' => now()->subHours(2),
            'expected_arrival_at' => now()->addHour(),
            'source' => 'operator_api',
        ], $overrides));

        foreach ($passengers as $index => $passenger) {
            ManifestPassenger::create([
                'id' => 'pax_'.$id.'_'.$index,
                'manifest_id' => $manifest->id,
                'full_name' => $passenger['name'],
                'nin' => $passenger['nin'] ?? (string) (22345678900 + $index),
                'seat' => $passenger['seat'],
                'verdict' => $passenger['verdict'] ?? 'clear',
                'sex' => 'F',
                'dob' => '1992-05-14',
                'phone' => '+234803111'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                'photo_url' => 'https://i.pravatar.cc/96?img='.(20 + $index),
                'nin_record' => [
                    'name' => $passenger['name'],
                    'dob' => '1992-05-14',
                    'sex' => 'F',
                    'phone' => '+234803111'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                ],
                'boarding_point' => 'Mile 3 Park, Lagos',
            ]);
        }

        return $manifest;
    }
}
