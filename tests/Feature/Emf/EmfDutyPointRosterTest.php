<?php

namespace Tests\Feature\Emf;

class EmfDutyPointRosterTest extends EmfApiTestCase
{
    public function test_duty_point_directory_detail_create_update_and_deactivate(): void
    {
        $directory = $this->getJson('/api/v1/manifest-checker/duty-points?mode=road')
            ->assertOk()
            ->assertJsonStructure(['data' => ['stats' => ['all', 'road', 'sea', 'air', 'rail', 'hospitality'], 'filters', 'data', 'pagination']])
            ->json('data');

        $this->assertGreaterThanOrEqual(1, $directory['stats']['road']);

        $created = $this->postJson('/api/v1/manifest-checker/duty-points', [
            'name' => 'Old GRA Hotels',
            'type' => 'hotel',
            'lgaId' => 'lga_test',
            'division' => 'Old GRA Division',
            'locationDetail' => 'Hotel cluster',
            'address' => 'Aba Road, GRA Phase 2',
            'landmark' => 'Old GRA hospitality corridor',
            'latitude' => 4.8192,
            'longitude' => 7.0151,
            'facilities' => [
                ['name' => 'Presidential Hotel', 'address' => 'Aba Road, GRA Phase 2', 'latitude' => 4.8192, 'longitude' => 7.0151],
                ['name' => 'Garden Court Hotel', 'address' => 'Tombia Street, GRA Phase 2', 'latitude' => 4.8231, 'longitude' => 7.0124, 'status' => 'inactive'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.dutyPoint.name', 'Old GRA Hotels')
            ->assertJsonPath('data.dutyPoint.mode', 'hospitality')
            ->assertJsonCount(2, 'data.facilities')
            ->json('data');

        $pointId = $created['dutyPointId'];
        $this->assertStringStartsWith('DP-', (string) $created['dutyPoint']['reference']);

        $this->getJson('/api/v1/manifest-checker/duty-points/'.$pointId)
            ->assertOk()
            ->assertJsonPath('data.dutyPoint.name', 'Old GRA Hotels')
            ->assertJsonPath('data.location.locationDetail', 'Hotel cluster')
            ->assertJsonPath('data.facilities.0.name', 'Presidential Hotel');

        $this->putJson('/api/v1/manifest-checker/duty-points/'.$pointId, [
            'division' => 'GRA Division',
            'landmark' => 'Updated landmark',
            'facilities' => [
                ['name' => 'Presidential Hotel', 'address' => 'Aba Road, GRA Phase 2'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.dutyPoint.division', 'GRA Division')
            ->assertJsonCount(1, 'data.facilities');

        $this->postJson('/api/v1/manifest-checker/duty-points/'.$pointId.'/deactivate', [
            'reason' => 'Temporary closure.',
        ])->assertOk()
            ->assertJsonPath('data.dutyPoint.status', 'inactive');

        $this->postJson('/api/v1/manifest-checker/duty-points/'.$pointId.'/reactivate')
            ->assertOk()
            ->assertJsonPath('data.dutyPoint.status', 'active');
    }

    public function test_team_assignment_edit_supervisor_regular_shift_and_remove(): void
    {
        $date = now()->startOfWeek()->addDay()->toDateString();

        $assigned = $this->postJson('/api/v1/manifest-checker/duty-roster/assign', [
            'dutyPointId' => 'dp_test',
            'date' => $date,
            'shift' => 'day',
            'supervisorId' => $this->responder->id,
            'officerIds' => [$this->officer->id, $this->responder->id],
            'assignmentType' => 'team',
            'notes' => 'Market day. Keep one officer at the gate.',
            'repeatWeekly' => true,
            'repeatWeeks' => 2,
        ])->assertOk()
            ->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.assignmentCount', 2)
            ->assertJsonPath('data.officerCount', 2)
            ->assertJsonPath('data.supervisor.officerId', $this->responder->id)
            ->json('data');

        $this->assertCount(2, $assigned['officers']);

        $this->getJson('/api/v1/manifest-checker/duty-roster?weekStart='.now()->startOfWeek()->toDateString().'&mode=road')
            ->assertOk()
            ->assertJsonStructure(['data' => ['weekStart', 'weekEnd', 'days', 'modeCounts', 'shifts', 'dutyPoints', 'availableOfficers']]);

        $this->getJson('/api/v1/manifest-checker/duty-roster/assignments/'.$assigned['rosterId'])
            ->assertOk()
            ->assertJsonPath('data.rosterId', $assigned['rosterId'])
            ->assertJsonPath('data.supervisor.officerId', $this->responder->id);

        $this->putJson('/api/v1/manifest-checker/duty-roster/assignments/'.$assigned['rosterId'], [
            'supervisorId' => $this->officer->id,
            'officerIds' => [$this->officer->id, $this->responder->id],
            'notes' => 'Updated notes.',
        ])->assertOk()
            ->assertJsonPath('data.supervisor.officerId', $this->officer->id);

        $this->postJson('/api/v1/manifest-checker/duty-roster/assignments/'.$assigned['rosterId'].'/supervisor', [
            'supervisorId' => $this->responder->id,
        ])->assertOk()
            ->assertJsonPath('data.supervisor.officerId', $this->responder->id);

        $this->postJson('/api/v1/manifest-checker/duty-roster/assignments/'.$assigned['rosterId'].'/officers', [
            'officerIds' => [$this->officer->id, $this->responder->id],
        ])->assertOk()
            ->assertJsonPath('data.officerCount', 2);

        $this->postJson('/api/v1/manifest-checker/duty-roster/assignments/'.$assigned['rosterId'].'/regular-shift', [
            'shiftLabel' => 'Day Watch',
        ])->assertOk()
            ->assertJsonPath('data.regularShift', true);

        $this->deleteJson('/api/v1/manifest-checker/duty-roster/assignments/'.$assigned['rosterId'])
            ->assertOk();
    }
}
