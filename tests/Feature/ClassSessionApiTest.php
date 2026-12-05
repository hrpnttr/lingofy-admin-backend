<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use Illuminate\Support\Carbon;

class ClassSessionApiTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 00:00:00');
    }

    public function test_weekly_repeat_creates_separate_dated_sessions_in_the_chosen_time_zone(): void
    {
        $owner = $this->staffMember('owner');
        $teacher = $this->staffMember('teacher');
        $classId = $this->classInTenant($this->tenantId);

        $this->postJson('/api/admin/class-sessions', [
            'class_id' => $classId,
            'instructor_id' => $teacher->id,
            'date' => '2026-11-16',
            'start_time' => '18:00',
            'end_time' => '19:30',
            'timezone' => 'Asia/Jakarta',
            'meeting_url' => 'https://meet.example.com/english',
            'repeat_weeks' => 3,
        ], $this->signedInAs($owner))
            ->assertCreated()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.starts_at', '2026-11-16T11:00:00Z')
            ->assertJsonPath('data.0.local_start', '18:00')
            ->assertJsonPath('data.2.local_date', '2026-11-30')
            ->assertJsonPath('data.0.display_status', 'upcoming');

        $this->assertSame(3, ClassSession::count());
    }

    public function test_local_time_stays_fixed_across_a_daylight_saving_change(): void
    {
        $owner = $this->staffMember('owner');
        $classId = $this->classInTenant($this->tenantId);

        $response = $this->postJson('/api/admin/class-sessions', [
            'class_id' => $classId,
            'instructor_id' => $owner->id,
            'date' => '2027-03-22',
            'start_time' => '18:00',
            'end_time' => '19:00',
            'timezone' => 'Europe/Berlin',
            'repeat_weeks' => 2,
        ], $this->signedInAs($owner))->assertCreated();

        $response->assertJsonPath('data.0.starts_at', '2027-03-22T17:00:00Z')
            ->assertJsonPath('data.1.starts_at', '2027-03-29T16:00:00Z')
            ->assertJsonPath('data.1.local_start', '18:00');
    }

    public function test_session_input_is_validated(): void
    {
        $owner = $this->staffMember('owner');
        $inactiveTeacher = $this->staffMember('teacher', ['is_active' => false]);
        $foreignClassId = $this->classInTenant($this->otherTenantId);

        $this->postJson('/api/admin/class-sessions', [
            'class_id' => $foreignClassId,
            'instructor_id' => $inactiveTeacher->id,
            'date' => '2026-11-16',
            'start_time' => '19:00',
            'end_time' => '18:00',
            'timezone' => 'Mars/Olympus',
            'meeting_url' => 'not a link',
            'repeat_weeks' => 27,
        ], $this->signedInAs($owner))->assertJsonValidationErrors([
            'class_id', 'instructor_id', 'end_time', 'timezone', 'meeting_url', 'repeat_weeks',
        ]);
    }

    public function test_an_instructor_cannot_be_double_booked(): void
    {
        $owner = $this->staffMember('owner');
        $teacher = $this->staffMember('teacher');
        $headers = $this->signedInAs($owner);
        $session = [
            'class_id' => $this->classInTenant($this->tenantId),
            'instructor_id' => $teacher->id,
            'date' => '2026-11-16',
            'start_time' => '18:00',
            'end_time' => '19:30',
            'timezone' => 'Asia/Jakarta',
        ];

        $this->postJson('/api/admin/class-sessions', $session, $headers)->assertCreated();
        $this->postJson('/api/admin/class-sessions', [...$session, 'start_time' => '19:00', 'end_time' => '20:00'], $headers)
            ->assertJsonValidationErrors(['instructor_id']);
        $this->postJson('/api/admin/class-sessions', [...$session, 'start_time' => '19:30', 'end_time' => '20:30'], $headers)
            ->assertCreated();
    }

    public function test_teacher_sees_and_cancels_only_their_own_sessions(): void
    {
        $teacher = $this->staffMember('teacher');
        $colleague = $this->staffMember('teacher');
        $classId = $this->classInTenant($this->tenantId);
        $own = $this->createSession($classId, $teacher->id);
        $colleagues = $this->createSession($classId, $colleague->id);
        $headers = $this->signedInAs($teacher);

        $this->getJson('/api/admin/class-sessions', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);

        $this->patchJson("/api/admin/class-sessions/{$own->id}/status", ['status' => 'cancelled', 'cancel_reason' => 'Teacher is sick'], $headers)
            ->assertOk()
            ->assertJsonPath('display_status', 'cancelled')
            ->assertJsonPath('cancel_reason', 'Teacher is sick');

        $this->patchJson("/api/admin/class-sessions/{$colleagues->id}/status", ['status' => 'cancelled'], $headers)->assertNotFound();
        $this->postJson('/api/admin/class-sessions', [], $headers)->assertForbidden();
        $this->putJson("/api/admin/class-sessions/{$own->id}", [], $headers)->assertForbidden();
    }

    public function test_restoring_a_session_clears_the_reason(): void
    {
        $owner = $this->staffMember('owner');
        $session = $this->createSession($this->classInTenant($this->tenantId), $owner->id, ['status' => 'cancelled', 'cancel_reason' => 'Holiday']);

        $this->patchJson("/api/admin/class-sessions/{$session->id}/status", ['status' => 'scheduled'], $this->signedInAs($owner))
            ->assertOk()
            ->assertJsonPath('display_status', 'upcoming')
            ->assertJsonPath('cancel_reason', null);
    }

    public function test_past_sessions_are_hidden_unless_requested(): void
    {
        $owner = $this->staffMember('owner');
        $classId = $this->classInTenant($this->tenantId);
        $this->createSession($classId, $owner->id, ['starts_at' => '2026-10-01 10:00:00', 'ends_at' => '2026-10-01 11:00:00']);
        $this->createSession($classId, $owner->id);
        $headers = $this->signedInAs($owner);

        $this->getJson('/api/admin/class-sessions', $headers)->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/class-sessions?include_past=1', $headers)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.display_status', 'ended');
    }

    public function test_recent_sessions_awaiting_attendance_stay_listed(): void
    {
        $owner = $this->staffMember('owner');
        $classId = $this->classInTenant($this->tenantId);
        $awaiting = $this->createSession($classId, $owner->id, ['starts_at' => '2026-11-14 10:00:00', 'ends_at' => '2026-11-14 11:00:00']);
        $this->createSession($classId, $owner->id, ['starts_at' => '2026-11-13 10:00:00', 'ends_at' => '2026-11-13 11:00:00', 'attendance_taken_at' => '2026-11-13 11:05:00']);

        $this->getJson('/api/admin/class-sessions', $this->signedInAs($owner))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $awaiting->id)
            ->assertJsonPath('data.0.display_status', 'ended');
    }

    public function test_date_range_uses_each_sessions_local_date(): void
    {
        $owner = $this->staffMember('owner');
        $classId = $this->classInTenant($this->tenantId);
        $this->createSession($classId, $owner->id, ['starts_at' => '2026-11-20 20:00:00', 'ends_at' => '2026-11-20 21:00:00', 'timezone' => 'Asia/Jakarta']);

        $headers = $this->signedInAs($owner);
        $this->getJson('/api/admin/class-sessions?from=2026-11-21&to=2026-11-21', $headers)->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/class-sessions?from=2026-11-20&to=2026-11-20', $headers)->assertJsonCount(0, 'data');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createSession(int $classId, int $instructorId, array $attributes = []): ClassSession
    {
        return ClassSession::create([
            'tenant_id' => $this->tenantId,
            'class_id' => $classId,
            'instructor_id' => $instructorId,
            'starts_at' => '2026-11-16 11:00:00',
            'ends_at' => '2026-11-16 12:30:00',
            'timezone' => 'Asia/Jakarta',
            'status' => 'scheduled',
            ...$attributes,
        ]);
    }
}
