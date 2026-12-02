<?php

namespace Tests\Feature\Emf;

use App\Models\Emf\AuditEvent;
use App\Models\Emf\Device;
use App\Models\Emf\OfficerSession;

class EmfOfficerDirectoryTest extends EmfApiTestCase
{
    public function test_officer_directory_profile_tabs_sessions_and_devices(): void
    {
        $directory = $this->getJson('/api/v1/manifest-checker/officers')
            ->assertOk()
            ->assertJsonPath('data.stats.total', 2)
            ->assertJsonPath('data.stats.active', 2)
            ->assertJsonStructure(['data' => [
                'stats', 'filters' => ['roles', 'units', 'lgas', 'statuses'], 'data', 'pagination',
            ]])->json('data');

        $this->assertNotEmpty($directory['filters']['roles']);

        $filtered = $this->getJson('/api/v1/manifest-checker/officers?status=active&role=duty_officer&search=Grace')
            ->assertOk()
            ->assertJsonPath('data.pagination.totalItems', 1)
            ->json('data');

        $this->assertSame($this->responder->id, $filtered['data'][0]['officerId']);

        $this->getJson('/api/v1/manifest-checker/officers/'.$this->responder->id)
            ->assertOk()
            ->assertJsonPath('data.officer.officerId', $this->responder->id)
            ->assertJsonStructure(['data' => ['personal', 'account', 'assignment']]);

        $this->getJson('/api/v1/manifest-checker/officers/'.$this->responder->id.'/access')
            ->assertOk()
            ->assertJsonStructure(['data' => ['currentAssignment', 'accessHistory']]);

        AuditEvent::create([
            'actor_id' => $this->responder->id,
            'actor_name' => $this->responder->full_name,
            'action' => 'field.check_started',
            'target_type' => 'field_check',
            'target_id' => 'fchk_demo',
            'detail' => 'Started a field check',
            'result' => 'done',
            'occurred_at' => now(),
        ]);

        $this->getJson('/api/v1/manifest-checker/officers/'.$this->responder->id.'/activity')
            ->assertOk()
            ->assertJsonPath('data.data.0.type', 'Check')
            ->assertJsonStructure(['data' => ['recent', 'data', 'pagination']]);

        $device = Device::query()->create([
            'id' => 'dev_directory_1',
            'officer_id' => $this->responder->id,
            'device_name' => 'Tecno Spark 20',
            'platform' => 'Android 14',
            'status' => 'approved',
            'requested_at' => now()->subDay(),
            'approved_at' => now()->subDay(),
        ]);

        $session = OfficerSession::query()->create([
            'id' => 'ems_directory_1',
            'officer_id' => $this->responder->id,
            'token_hash' => hash('sha256', 'directory-session'),
            'expires_at' => now()->addHour(),
            'ip' => '102.89.34.10',
            'user_agent' => 'Tecno Spark 20 / Android 14',
        ]);

        $this->getJson('/api/v1/manifest-checker/officers/'.$this->responder->id.'/account')
            ->assertOk()
            ->assertJsonPath('data.account.statusLabel', 'Active')
            ->assertJsonCount(1, 'data.devices')
            ->assertJsonCount(1, 'data.sessions');

        $this->getJson('/api/v1/manifest-checker/officers/'.$this->responder->id.'/sessions')
            ->assertOk()
            ->assertJsonPath('data.data.0.sessionId', $session->id);

        $this->deleteJson('/api/v1/manifest-checker/officers/'.$this->responder->id.'/sessions/'.$session->id)
            ->assertOk();

        $this->assertNotNull($session->fresh()->revoked_at);

        $this->getJson('/api/v1/manifest-checker/officers/'.$this->responder->id.'/devices')
            ->assertOk()
            ->assertJsonPath('data.data.0.deviceId', $device->id);

        $this->postJson('/api/v1/manifest-checker/officers/'.$this->responder->id.'/devices/'.$device->id.'/sign-out')
            ->assertOk();
    }

    public function test_role_directory_catalog_and_permission_matrix_editing(): void
    {
        $this->getJson('/api/v1/manifest-checker/roles')
            ->assertOk()
            ->assertJsonStructure(['data' => ['data', 'counts', 'filters' => ['categories', 'modules', 'actions'], 'pagination']])
            ->assertJsonPath('data.data.0.isSystem', true);

        $this->getJson('/api/v1/manifest-checker/roles/catalog')
            ->assertOk()
            ->assertJsonStructure(['data' => ['modules', 'actions']]);

        $role = $this->getJson('/api/v1/manifest-checker/roles/role_duty_officer')
            ->assertOk()
            ->assertJsonPath('data.roleKey', 'duty_officer')
            ->assertJsonStructure(['data' => ['matrix', 'users', 'catalog']])
            ->json('data');

        $this->assertTrue($role['matrix']['manifest_checker']['view']);

        $updated = $this->putJson('/api/v1/manifest-checker/roles/role_duty_officer', [
            'matrix' => [
                'manifest_checker' => ['view' => false, 'create' => false],
                'alerts' => ['view' => true],
            ],
        ])->assertOk()
            ->assertJsonPath('data.matrix.manifest_checker.view', false)
            ->assertJsonPath('data.matrix.alerts.view', true)
            ->json('data');

        $this->assertNotContains('manifests:read', $updated['permissions']);
        $this->assertContains('alerts:read', $updated['permissions']);
        $this->assertNotContains('manifests:read', $this->responder->fresh()->permissions());

        $created = $this->postJson('/api/v1/manifest-checker/roles', [
            'name' => 'Corridor Liaison',
            'roleKey' => 'corridor_liaison',
            'description' => 'Read-only corridor liaison.',
            'category' => 'Custom',
            'permissions' => ['dashboard:read', 'manifests:read'],
        ])->assertCreated()
            ->assertJsonPath('data.roleKey', 'corridor_liaison')
            ->assertJsonPath('data.isSystem', false)
            ->json('data');

        $this->deleteJson('/api/v1/manifest-checker/roles/'.$created['roleId'])
            ->assertOk();
    }
}
