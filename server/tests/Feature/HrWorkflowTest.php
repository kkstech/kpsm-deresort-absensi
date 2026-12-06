<?php

namespace Tests\Feature;

use App\Actions\CalculateCycleAllowance;
use App\Actions\PublishSchedule;
use App\Actions\RecordAttendance;
use App\Models\AllowancePolicy;
use App\Models\AllowanceResult;
use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\DeviceRegistration;
use App\Models\Employee;
use App\Models\EmployeeLevel;
use App\Models\EmployeeLevelAssignment;
use App\Models\LatePermission;
use App\Models\LeaveRequest;
use App\Models\Position;
use App\Models\ShiftTemplate;
use App\Models\User;
use Database\Seeders\MasterDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MasterDataSeeder::class);
        $this->travelTo('2026-10-24 03:00:00');
        $this->admin = User::factory()->role('admin')->create();
        $this->actingAs($this->admin);
    }

    public function test_published_cycle_receives_full_allowance_without_attendance(): void
    {
        $employee = $this->employee('ALW-1', '2026-01-01');
        $level = EmployeeLevel::query()->create(['code' => 'L2', 'name' => 'Level 2']);
        $employee->update(['level_id' => $level->id]);
        EmployeeLevelAssignment::query()->create(['employee_id' => $employee->id, 'level_id' => $level->id, 'effective_from' => '2026-01-01']);
        AllowancePolicy::query()->create(['level_id' => $level->id, 'effective_from' => '2026-01-01', 'meal_amount' => 7500, 'transport_amount' => 12000]);

        $template = ShiftTemplate::query()->with('sessions')->where('name', 'Reguler')->firstOrFail();
        $schedules = app(PublishSchedule::class);
        $assignment = $schedules->upsert($employee, '2026-10-25', $template, $this->admin);
        $schedules->publish('2026-10-25', '2026-10-25', [$employee->id]);
        $session = $assignment->sessions()->firstOrFail();
        $sessionId = $session->id;

        $allowance = AllowanceResult::query()->where('employee_id', $employee->id)->where('work_date', '2026-10-25')->firstOrFail();
        $this->assertSame('ELIGIBLE', $allowance->status);
        $this->assertSame(0, $allowance->verified_minutes);
        $this->assertSame(7500, $allowance->meal_amount);
        $this->assertSame(12000, $allowance->transport_amount);
        $this->getJson('/admin/api/allowances?from=2026-10-25&to=2026-10-25')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'ELIGIBLE')
            ->assertJsonPath('summary.eligible_cycles', 1);

        $this->travelTo($session->start_at->toDateTimeString());
        $attendance = app(RecordAttendance::class);
        $attendance->handle($employee, $this->event($sessionId, '11111111-1111-4111-8111-111111111111', 'CHECK_IN'));
        $this->assertSame('ELIGIBLE', $allowance->fresh()->status);
        $this->assertSame(7500, $allowance->fresh()->meal_amount);

        $this->travelTo($session->end_at->toDateTimeString());
        $attendance->handle($employee, $this->event($sessionId, '22222222-2222-4222-8222-222222222222', 'CHECK_OUT'));
        $updatedAllowance = $allowance->fresh();
        $this->assertSame('ELIGIBLE', $updatedAllowance->status);
        $this->assertSame(480, $updatedAllowance->verified_minutes);
        $this->assertSame(7500, $updatedAllowance->meal_amount);
        $this->assertSame(12000, $updatedAllowance->transport_amount);

        AllowancePolicy::query()->create(['level_id' => $level->id, 'effective_from' => '2026-10-26', 'meal_amount' => 9000, 'transport_amount' => 15000]);
        $this->assertSame(7500, $updatedAllowance->fresh()->meal_amount);
        $this->assertSame(12000, $updatedAllowance->fresh()->transport_amount);
    }

    public function test_late_checkin_does_not_reduce_allowance_and_legacy_results_are_recalculated(): void
    {
        $employee = $this->employee('ALW-LATE', '2026-01-01');
        $level = EmployeeLevel::query()->create(['code' => 'L-LATE', 'name' => 'Level Late']);
        $employee->update(['level_id' => $level->id]);
        EmployeeLevelAssignment::query()->create(['employee_id' => $employee->id, 'level_id' => $level->id, 'effective_from' => '2026-01-01']);
        AllowancePolicy::query()->create(['level_id' => $level->id, 'effective_from' => '2026-01-01', 'meal_amount' => 7500, 'transport_amount' => 12000]);

        $template = ShiftTemplate::query()->with('sessions')->where('name', 'Reguler')->firstOrFail();
        $assignment = app(PublishSchedule::class)->upsert($employee, '2026-10-25', $template, $this->admin);
        app(PublishSchedule::class)->publish('2026-10-25', '2026-10-25', [$employee->id]);
        $session = $assignment->sessions()->firstOrFail();
        $session->update(['policy_snapshot' => [...$session->policy_snapshot, 'checkin_early_minutes' => 60]]);
        $attendance = app(RecordAttendance::class);

        $this->travelTo($session->start_at->addMinutes(75)->toDateTimeString());
        $attendance->handle($employee, $this->event($session->id, '55555555-5555-4555-8555-555555555555', 'CHECK_IN'));
        $this->travelTo($session->end_at->toDateTimeString());
        $attendance->handle($employee, $this->event($session->id, '66666666-6666-4666-8666-666666666666', 'CHECK_OUT'));

        $record = AttendanceRecord::query()->where('shift_session_id', $session->id)->firstOrFail();
        $result = AllowanceResult::query()->where('shift_assignment_id', $assignment->id)->firstOrFail();

        $this->assertSame(75, $record->raw_late_minutes);
        $this->assertTrue($record->is_late);
        $this->assertSame(465, $record->verified_minutes);
        $this->assertSame('ELIGIBLE', $result->status);
        $this->assertSame(7500, $result->meal_amount);
        $this->assertSame(12000, $result->transport_amount);

        $record->update(['raw_late_minutes' => 0]);
        $result->update(['status' => 'NO_VERIFIED_ATTENDANCE', 'meal_amount' => 0, 'transport_amount' => 0]);
        $migration = require database_path('migrations/2026_12_06_053908_recalculate_scheduled_cycle_allowances.php');
        $migration->up();

        $this->assertSame('ELIGIBLE', $result->fresh()->status);
        $this->assertSame(7500, $result->fresh()->meal_amount);
        $this->assertSame(12000, $result->fresh()->transport_amount);
    }

    public function test_absence_during_part_of_a_split_cycle_does_not_reduce_allowance(): void
    {
        $employee = $this->employee('ALW-SPLIT', '2026-01-01');
        $level = EmployeeLevel::query()->create(['code' => 'L-SPLIT', 'name' => 'Level Split']);
        $employee->update(['level_id' => $level->id]);
        EmployeeLevelAssignment::query()->create(['employee_id' => $employee->id, 'level_id' => $level->id, 'effective_from' => '2026-01-01']);
        AllowancePolicy::query()->create(['level_id' => $level->id, 'effective_from' => '2026-01-01', 'meal_amount' => 8000, 'transport_amount' => 14000]);
        $assignment = app(PublishSchedule::class)->upsertCustom($employee, '2026-10-25', [
            'name' => 'Split pagi', 'sessions' => [
                ['seq' => 1, 'start_date' => '2026-10-25', 'start_time' => '08:00', 'end_date' => '2026-10-25', 'end_time' => '12:00'],
                ['seq' => 2, 'start_date' => '2026-10-25', 'start_time' => '14:00', 'end_date' => '2026-10-25', 'end_time' => '18:00'],
            ],
        ], $this->admin);
        app(PublishSchedule::class)->publish('2026-10-25', '2026-10-25', [$employee->id]);
        $session = $assignment->sessions()->where('seq', 1)->firstOrFail();
        $sessionId = $session->id;

        $this->travelTo($session->start_at->toDateTimeString());
        app(RecordAttendance::class)->handle($employee, $this->event($sessionId, '33333333-3333-4333-8333-333333333333', 'CHECK_IN'));
        $this->travelTo($session->end_at->toDateTimeString());
        app(RecordAttendance::class)->handle($employee, $this->event($sessionId, '44444444-4444-4444-8444-444444444444', 'CHECK_OUT'));

        $result = AllowanceResult::query()->where('shift_assignment_id', $assignment->id)->firstOrFail();
        $this->assertSame('ELIGIBLE', $result->status);
        $this->assertSame(240, $result->verified_minutes);
        $this->assertSame(8000, $result->meal_amount);
        $this->assertSame(14000, $result->transport_amount);
        $this->assertSame(1, AllowanceResult::query()->where('shift_assignment_id', $assignment->id)->count());
    }

    public function test_allowance_threshold_combines_verified_minutes_from_two_daily_assignments_once(): void
    {
        $employee = $this->employee('ALW-DOUBLE', '2026-01-01');
        $level = EmployeeLevel::query()->create(['code' => 'L-DOUBLE', 'name' => 'Level Double']);
        $employee->update(['level_id' => $level->id]);
        EmployeeLevelAssignment::query()->create(['employee_id' => $employee->id, 'level_id' => $level->id, 'effective_from' => '2026-01-01']);
        AllowancePolicy::query()->create(['level_id' => $level->id, 'effective_from' => '2026-01-01', 'meal_amount' => 8000, 'transport_amount' => 14000]);

        $morning = ShiftTemplate::query()->create(['name' => 'Reguler pagi 4 jam', 'type' => 'regular']);
        $morning->sessions()->create(['seq' => 1, 'local_start' => '08:00', 'local_end' => '12:00', 'day_offset' => 0, 'unpaid_break_minutes' => 0]);
        $afternoon = ShiftTemplate::query()->create(['name' => 'Reguler sore 4 jam', 'type' => 'regular']);
        $afternoon->sessions()->create(['seq' => 1, 'local_start' => '13:00', 'local_end' => '17:00', 'day_offset' => 0, 'unpaid_break_minutes' => 0]);
        $schedules = app(PublishSchedule::class);
        $first = $schedules->upsert($employee, '2026-10-25', $morning, $this->admin);
        $second = $schedules->upsert($employee, '2026-10-25', $afternoon, $this->admin);

        foreach ([$first, $second] as $assignment) {
            $session = $assignment->sessions->firstOrFail();
            AttendanceRecord::query()->create([
                'shift_session_id' => $session->id,
                'employee_id' => $employee->id,
                'check_in_at' => $session->start_at,
                'check_out_at' => $session->end_at,
                'status' => 'COMPLETE',
                'verified_minutes' => 240,
            ]);
        }

        $result = app(CalculateCycleAllowance::class)->refresh($second);

        $this->assertSame('ELIGIBLE', $result?->status);
        $this->assertSame(480, $result?->verified_minutes);
        $this->assertSame(1, AllowanceResult::query()->where('employee_id', $employee->id)->where('work_date', '2026-10-25')->count());
        $this->assertSame($first->id, $result?->shift_assignment_id);
    }

    public function test_allowance_preview_counts_two_assignments_on_one_date_as_one_cycle(): void
    {
        $employee = $this->employee('ALW-PREVIEW-DOUBLE', '2026-01-01');
        $morning = ShiftTemplate::query()->create(['name' => 'Reguler pagi preview', 'type' => 'regular']);
        $morning->sessions()->create(['seq' => 1, 'local_start' => '08:00', 'local_end' => '12:00', 'day_offset' => 0, 'unpaid_break_minutes' => 0]);
        $afternoon = ShiftTemplate::query()->create(['name' => 'Reguler sore preview', 'type' => 'regular']);
        $afternoon->sessions()->create(['seq' => 1, 'local_start' => '13:00', 'local_end' => '17:00', 'day_offset' => 0, 'unpaid_break_minutes' => 0]);
        $schedules = app(PublishSchedule::class);
        $schedules->upsert($employee, '2026-10-25', $morning, $this->admin);
        $schedules->upsert($employee, '2026-10-25', $afternoon, $this->admin);

        $this->postJson('/admin/api/allowance-overrides/preview', [
            'employee_id' => $employee->id,
            'effective_from' => '2026-10-25',
            'meal_amount' => 9000,
            'reason' => 'Penyesuaian tarif tunjangan',
        ])->assertOk()->assertJsonPath('data.affected_cycles', 1);
    }

    public function test_approved_attendance_permission_exempts_closed_cycle_from_eight_hour_minimum(): void
    {
        $employee = $this->employee('ALW-EXCEPTION', '2026-01-01');
        $level = EmployeeLevel::query()->create(['code' => 'L-EXCEPTION', 'name' => 'Level Exception']);
        $employee->update(['level_id' => $level->id]);
        EmployeeLevelAssignment::query()->create(['employee_id' => $employee->id, 'level_id' => $level->id, 'effective_from' => '2026-01-01']);
        AllowancePolicy::query()->create(['level_id' => $level->id, 'effective_from' => '2026-01-01', 'meal_amount' => 8000, 'transport_amount' => 14000]);
        $assignment = app(PublishSchedule::class)->upsertCustom($employee, '2026-10-25', [
            'name' => 'Split dengan izin', 'sessions' => [
                ['seq' => 1, 'start_date' => '2026-10-25', 'start_time' => '08:00', 'end_date' => '2026-10-25', 'end_time' => '12:00'],
                ['seq' => 2, 'start_date' => '2026-10-25', 'start_time' => '14:00', 'end_date' => '2026-10-25', 'end_time' => '18:00'],
            ],
        ], $this->admin);
        app(PublishSchedule::class)->publish('2026-10-25', '2026-10-25', [$employee->id]);
        $first = $assignment->sessions()->where('seq', 1)->firstOrFail();
        AttendanceRecord::query()->create([
            'shift_session_id' => $first->id,
            'employee_id' => $employee->id,
            'check_in_at' => $first->start_at,
            'check_out_at' => $first->end_at,
            'status' => 'VERIFIED',
            'verified_minutes' => 240,
        ]);
        LatePermission::query()->create([
            'shift_session_id' => $first->id,
            'permission_type' => 'early_departure',
            'employee_id' => $employee->id,
            'requester_id' => $this->admin->id,
            'leave_at' => $first->end_at,
            'reason' => 'Izin disetujui',
            'status' => 'APPROVED',
            'decided_by' => $this->admin->id,
            'decided_at' => $first->end_at,
            'decision_reason' => 'Disetujui',
        ]);

        $this->travelTo('2026-10-25 12:00:00');
        $result = app(CalculateCycleAllowance::class)->refresh($assignment);

        $this->assertSame('ELIGIBLE', $result->status);
        $this->assertSame(240, $result->verified_minutes);
        $this->assertSame(8000, $result->meal_amount);
    }

    public function test_leave_balance_prorates_first_year_reserves_pending_and_refunds_once(): void
    {
        $user = User::factory()->create();
        $employee = $this->employee('LEV-1', '2026-04-15', $user);
        $device = DeviceRegistration::query()->create(['user_id' => $user->id, 'device_uuid' => 'leave-phone']);
        $token = $user->createToken("device:{$device->id}")->plainTextToken;

        $this->postJson('/admin/api/leave-settings/confirm', ['reason' => 'Saldo awal diperiksa HRD'])->assertOk();
        $this->app['auth']->forgetGuards();
        $balance = $this->withToken($token)->getJson('/api/v1/me/leave-balance')->assertOk();
        $balance->assertJsonPath('data.regular.entitled', 9)->assertJsonPath('data.day_off.entitled', 3);

        $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-06', 'type' => 'regular', 'reason' => 'Keperluan keluarga',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-07', 'type' => 'regular', 'reason' => 'Keperluan keluarga',
        ])->assertCreated()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.approval_tier', 'admin');
        $this->withToken($token)->getJson('/api/v1/me/leave-balance')
            ->assertOk()->assertJsonPath('data.regular.reserved', 1)->assertJsonPath('data.regular.available', 8);

        $requestId = LeaveRequest::query()->where('employee_id', $employee->id)->value('id');
        $this->assertDatabaseHas('leave_requests', ['id' => $requestId, 'approval_tier' => 'admin']);
        $superAdmin = User::factory()->role('super_admin')->create();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->getJson('/admin/api/leaves?status=PENDING')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->admin)->postJson("/admin/api/leaves/{$requestId}/decision", [
            'decision' => 'APPROVED', 'decision_reason' => 'Disetujui',
        ])->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/leave-balance')
            ->assertOk()->assertJsonPath('data.regular.used', 1)->assertJsonPath('data.regular.reserved', 0);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->postJson("/admin/api/leaves/{$requestId}/cancel-approved", ['reason' => 'Jadwal berubah'])
            ->assertForbidden();
        $this->actingAs($superAdmin)->postJson("/admin/api/leaves/{$requestId}/cancel-approved", ['reason' => 'Jadwal berubah'])
            ->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/leave-balance')
            ->assertOk()->assertJsonPath('data.regular.used', 0)->assertJsonPath('data.regular.available', 9);
        $this->app['auth']->forgetGuards();
        $this->actingAs($superAdmin)->postJson("/admin/api/leaves/{$requestId}/cancel-approved", ['reason' => 'Ulangi'])
            ->assertStatus(409);
    }

    public function test_level_setting_change_reroutes_pending_leave_requests(): void
    {
        $user = User::factory()->create();
        $employee = $this->employee('LEV-MGR', '2026-04-15', $user);
        $level = EmployeeLevel::query()->create([
            'code' => 'MGR',
            'name' => 'Manager',
            'requires_super_admin_approval' => true,
        ]);
        $employee->update(['level_id' => $level->id]);
        $device = DeviceRegistration::query()->create(['user_id' => $user->id, 'device_uuid' => 'leave-manager-phone']);
        $token = $user->createToken("device:{$device->id}")->plainTextToken;
        $superAdmin = User::factory()->role('super_admin')->create();

        $this->postJson('/admin/api/leave-settings/confirm', ['reason' => 'Saldo awal diperiksa HRD'])->assertOk();
        $this->app['auth']->forgetGuards();
        $request = $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-08',
            'type' => 'regular',
            'reason' => 'Keperluan keluarga',
        ])->assertCreated()->assertJsonPath('data.approval_tier', 'super_admin');
        $requestId = $request->json('data.id');
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $superAdmin->id]);
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $this->admin->id]);
        $this->actingAs($this->admin)->getJson('/admin/api/leaves?status=PENDING')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->postJson("/admin/api/leaves/{$requestId}/decision", [
            'decision' => 'APPROVED', 'decision_reason' => 'Belum menjadi kewenangan Admin',
        ])->assertForbidden();

        $this->actingAs($this->admin)->putJson("/admin/api/employee-levels/{$level->id}", [
            'code' => 'MGR',
            'name' => 'Manager',
            'requires_super_admin_approval' => false,
        ])->assertOk()->assertJsonPath('data.requires_super_admin_approval', false);
        $this->assertSame('admin', $employee->fresh()->approvalTierFor('2026-11-08'));
        $this->assertDatabaseHas('leave_requests', ['id' => $requestId, 'approval_tier' => 'admin']);

        $this->actingAs($this->admin)->getJson('/admin/api/leaves?status=PENDING')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->admin)->postJson("/admin/api/leaves/{$requestId}/decision", [
            'decision' => 'APPROVED', 'decision_reason' => 'Disetujui',
        ])->assertOk()->assertJsonPath('data.status', 'APPROVED');
    }

    public function test_hr_can_open_next_year_leave_balance_before_employee_requests_it(): void
    {
        $user = User::factory()->create();
        $this->employee('LEV-NEXT', '2026-01-01', $user);
        $device = DeviceRegistration::query()->create(['user_id' => $user->id, 'device_uuid' => 'leave-next-phone']);
        $token = $user->createToken("device:{$device->id}")->plainTextToken;

        $this->putJson('/admin/api/leave-settings', [
            'year' => 2027, 'regular_quota' => 12, 'day_off_quota' => 4, 'reason' => 'Tetapkan kuota tahun depan',
        ])->assertOk()->assertJsonPath('data.year', 2027);
        $opening = $this->postJson('/admin/api/leave-settings/confirm', ['year' => 2027, 'reason' => 'Saldo tahun depan diperiksa'])->assertOk();
        $this->assertNotNull($opening->json('data.opening_confirmed_at'));

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2027-01-10', 'type' => 'regular', 'reason' => 'Keperluan keluarga',
        ])->assertCreated()->assertJsonPath('data.status', 'PENDING');
    }

    public function test_leave_types_are_master_data_with_year_specific_quotas_and_inactive_history(): void
    {
        $user = User::factory()->create();
        $employee = $this->employee('LEV-TYPE', '2025-01-01', $user);
        $device = DeviceRegistration::query()->create(['user_id' => $user->id, 'device_uuid' => 'leave-type-phone']);
        $token = $user->createToken("device:{$device->id}")->plainTextToken;

        $this->postJson('/admin/api/leave-settings/confirm', ['reason' => 'Saldo awal diperiksa HRD'])->assertOk();
        $created = $this->postJson('/admin/api/leave-types', [
            'name' => 'Cuti Khusus', 'default_quota' => 6, 'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.code', 'cuti_khusus');
        $typeId = $created->json('data.id');

        $settings = $this->getJson('/admin/api/leave-settings?year=2026')->assertOk()->json('data');
        $currentQuota = collect($settings['quotas'])->firstWhere('type', 'cuti_khusus');
        $this->assertSame(0, $currentQuota['quota']);
        $this->assertSame(6, $currentQuota['default_quota']);

        $this->putJson('/admin/api/leave-settings', [
            'year' => 2026,
            'quotas' => [['type' => 'cuti_khusus', 'quota' => 6]],
            'reason' => 'Tetapkan kuota cuti khusus',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $types = $this->withToken($token)->getJson('/api/v1/leave-types')->assertOk()->json('data');
        $this->assertTrue(collect($types)->contains('code', 'cuti_khusus'));
        $newYearBalance = $this->withToken($token)->getJson('/api/v1/me/leave-balance?year=2027')->assertOk()->json('data');
        $this->assertSame(6, collect($newYearBalance['types'])->firstWhere('code', 'cuti_khusus')['quota']);

        $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-10', 'type' => 'cuti_khusus', 'reason' => 'Keperluan khusus',
        ])->assertCreated()->assertJsonPath('data.leave_type.name', 'Cuti Khusus');
        $currentBalance = $this->withToken($token)->getJson('/api/v1/me/leave-balance?year=2026')->assertOk()->json('data');
        $currentTypeBalance = collect($currentBalance['types'])->firstWhere('code', 'cuti_khusus');
        $this->assertSame(1, $currentTypeBalance['reserved']);
        $this->assertSame(5, $currentTypeBalance['available']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->putJson("/admin/api/leave-types/{$typeId}", [
            'name' => 'Cuti Khusus', 'default_quota' => 6, 'is_active' => false,
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/leaves')
            ->assertOk()->assertJsonPath('data.0.leave_type.name', 'Cuti Khusus');
        $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-12', 'type' => 'cuti_khusus', 'reason' => 'Keperluan khusus lain',
        ])->assertUnprocessable();
        $inactiveBalance = $this->withToken($token)->getJson('/api/v1/me/leave-balance?year=2026')->assertOk()->json('data');
        $inactiveTypeBalance = collect($inactiveBalance['types'])->firstWhere('code', 'cuti_khusus');
        $this->assertFalse($inactiveTypeBalance['is_active']);
        $this->assertSame(1, $inactiveTypeBalance['reserved']);
    }

    public function test_contract_change_is_historical_and_expiry_does_not_deactivate_employee(): void
    {
        $this->postJson('/admin/api/employees', [
            'code' => 'CON-1', 'name' => 'Pegawai Kontrak', 'department_id' => Department::query()->value('id'),
            'position_id' => Position::query()->value('id'), 'status' => 'active', 'started_on' => '2026-01-10',
        ])->assertCreated();
        $employee = Employee::query()->where('code', 'CON-1')->firstOrFail();
        $this->postJson("/admin/api/employees/{$employee->id}/employment", [
            'type' => 'contract', 'starts_on' => '2026-10-25', 'ends_on' => '2026-11-01', 'reason' => 'Perpanjangan kontrak',
        ])->assertOk();

        $this->assertDatabaseHas('employment_terms', ['employee_id' => $employee->id, 'type' => 'unknown', 'ends_on' => '2026-10-24']);
        $this->assertDatabaseHas('employment_terms', ['employee_id' => $employee->id, 'type' => 'contract', 'ends_on' => '2026-11-01']);
        $this->getJson('/admin/api/employment-alerts?days=30')->assertOk()->assertJsonPath('data.0.status', 'soon');
        $this->assertSame('active', $employee->fresh()->status);
    }

    public function test_initial_contract_can_be_recorded_with_its_historical_start_date(): void
    {
        $this->postJson('/admin/api/employees', [
            'code' => 'CON-HIST', 'name' => 'Pegawai Lama', 'department_id' => Department::query()->value('id'),
            'position_id' => Position::query()->value('id'), 'status' => 'active', 'started_on' => '2020-01-10',
        ])->assertCreated();
        $employee = Employee::query()->where('code', 'CON-HIST')->firstOrFail();

        $this->postJson("/admin/api/employees/{$employee->id}/employment", [
            'type' => 'contract', 'starts_on' => '2020-01-10', 'ends_on' => '2026-12-31', 'reason' => 'Input kontrak sebelum sistem dibuat',
        ])->assertOk()
            ->assertJsonPath('data.type', 'contract')
            ->assertJsonPath('data.starts_on', '2020-01-10');

        $this->assertDatabaseCount('employment_terms', 1);
        $this->assertDatabaseHas('employment_terms', [
            'employee_id' => $employee->id,
            'type' => 'contract',
            'starts_on' => '2020-01-10',
            'ends_on' => '2026-12-31',
        ]);
        $this->assertSame('2026-12-31', $employee->fresh()->ended_on);

        $this->postJson("/admin/api/employees/{$employee->id}/employment", [
            'type' => 'contract', 'starts_on' => '2020-01-09', 'ends_on' => '2026-12-31', 'reason' => 'Tanggal sebelum mulai kerja',
        ])->assertUnprocessable();
    }

    public function test_multi_day_leave_request_reserves_quota_detects_conflicts_and_approves_all_days(): void
    {
        $user = User::factory()->create();
        $employee = $this->employee('LEV-MULTI', '2026-01-01', $user);
        $device = DeviceRegistration::query()->create(['user_id' => $user->id, 'device_uuid' => 'multi-leave-phone']);
        $token = $user->createToken("device:{$device->id}")->plainTextToken;

        $this->postJson('/admin/api/leave-settings/confirm', ['reason' => 'Saldo awal diperiksa HRD'])->assertOk();
        $this->app['auth']->forgetGuards();

        // 1. Validation fails if end_date is before work_date
        $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-10',
            'end_date' => '2026-11-08',
            'type' => 'regular',
            'reason' => 'Libur terbalik',
        ])->assertStatus(422);

        // 2. Submit multi-day leave for 3 days: 2026-11-10 to 2026-11-12
        $res = $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-10',
            'end_date' => '2026-11-12',
            'type' => 'regular',
            'reason' => 'Libur 3 hari berturut-turut',
        ])->assertCreated();

        $res->assertJsonPath('data.work_date', '2026-11-10')
            ->assertJsonPath('data.end_date', '2026-11-12')
            ->assertJsonPath('data.days_count', 3)
            ->assertJsonPath('data.status', 'PENDING');

        // Balance should reserve 3 days
        $this->withToken($token)->getJson('/api/v1/me/leave-balance')
            ->assertOk()
            ->assertJsonPath('data.regular.reserved', 3)
            ->assertJsonPath('data.regular.available', 9); // 12 - 3 = 9

        // 3. Overlapping single day or multi-day leave is rejected
        $this->withToken($token)->postJson('/api/v1/leaves', [
            'work_date' => '2026-11-11',
            'type' => 'regular',
            'reason' => 'Tumpang tindih',
        ])->assertStatus(409)->assertJsonPath('code', 'LEAVE_ALREADY_REQUESTED');

        // 4. Admin approves the 3-day leave
        $requestId = $res->json('data.id');
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->role('super_admin')->create())->postJson("/admin/api/leaves/{$requestId}/decision", [
            'decision' => 'APPROVED',
            'decision_reason' => 'Disetujui 3 hari',
        ])->assertOk()->assertJsonPath('data.status', 'APPROVED');

        // Balance reflects 3 used days
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/leave-balance')
            ->assertOk()
            ->assertJsonPath('data.regular.used', 3)
            ->assertJsonPath('data.regular.reserved', 0)
            ->assertJsonPath('data.regular.available', 9);

        // 5. Admin direct multi-day leave for 2 days
        $this->app['auth']->forgetGuards();
        $directLeave = [
            'employee_id' => $employee->id,
            'work_date' => '2026-11-20',
            'end_date' => '2026-11-21',
            'type' => 'regular',
            'reason' => 'Cuti langsung HR 2 hari',
        ];
        $this->actingAs($this->admin)->postJson('/admin/api/leaves/direct', $directLeave)->assertForbidden();
        $this->actingAs(User::factory()->role('super_admin')->create())->postJson('/admin/api/leaves/direct', $directLeave)
            ->assertCreated()->assertJsonPath('data.days_count', 2)->assertJsonPath('data.status', 'APPROVED');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/leave-balance')
            ->assertOk()
            ->assertJsonPath('data.regular.used', 5)
            ->assertJsonPath('data.regular.available', 7);
    }

    private function employee(string $code, string $startedOn, ?User $user = null): Employee
    {
        return Employee::query()->create($this->completeEmployeeAttrs([
            'code' => $code, 'name' => "Karyawan {$code}", 'status' => 'active', 'started_on' => $startedOn,
            'user_id' => $user?->id,
            'department_id' => Department::query()->value('id'), 'position_id' => Position::query()->value('id'),
        ]));
    }

    private function event(int $sessionId, string $uuid, string $type): array
    {
        return ['event_uuid' => $uuid, 'shift_session_id' => $sessionId, 'event_type' => $type, 'device_id' => 'hr-test-device', 'captured_offline' => false];
    }
}
