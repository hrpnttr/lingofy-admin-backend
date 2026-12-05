<?php

namespace Tests\Feature;

use App\Attendance\AttendanceRate;
use App\Models\ClassSession;
use App\Models\SessionExcuse;
use App\Models\TenantAdmin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceApiTest extends TenantApiTestCase
{
    private TenantAdmin $teacher;

    private int $courseId;

    private ClassSession $session;

    /**
     * @var array<string, int>
     */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-16 11:30:00');

        $this->teacher = $this->staffMember('teacher');
        $classId = $this->classInTenant($this->tenantId);
        $this->courseId = (int) DB::table('classes')->where('id', $classId)->value('course_id');
        foreach (['Ana', 'Ben', 'Cara', 'Dev'] as $name) {
            $this->students[$name] = $this->enrolledStudent($name, [$this->courseId]);
        }
        $this->enrolledStudent('Inactive Ivy', [$this->courseId], ['is_active' => false]);
        $this->enrolledStudent('Other Course Olu', [999]);

        $this->session = ClassSession::create([
            'tenant_id' => $this->tenantId,
            'class_id' => $classId,
            'instructor_id' => $this->teacher->id,
            'starts_at' => '2026-11-16 11:00:00',
            'ends_at' => '2026-11-16 12:30:00',
            'timezone' => 'Asia/Jakarta',
            'status' => 'scheduled',
        ]);
    }

    /**
     * @param  array<string, array{0: string, 1?: ?string}>  $marks
     * @return list<array<string, mixed>>
     */
    private function entries(array $marks): array
    {
        return collect($marks)->map(fn (array $mark, string $name) => [
            'student_id' => $this->students[$name],
            'status' => $mark[0],
            'excuse_reason' => $mark[1] ?? null,
        ])->values()->all();
    }

    public function test_roster_lists_active_students_enrolled_in_the_course(): void
    {
        $this->getJson("/api/admin/class-sessions/{$this->session->id}/attendance", $this->signedInAs($this->teacher))
            ->assertOk()
            ->assertJsonPath('can_take', true)
            ->assertJsonPath('can_edit', false)
            ->assertJsonCount(4, 'roster')
            ->assertJsonPath('roster.0.full_name', 'Ana');
    }

    public function test_teacher_saves_attendance_once_and_it_is_final(): void
    {
        $headers = $this->signedInAs($this->teacher);
        SessionExcuse::create([
            'session_id' => $this->session->id, 'student_id' => $this->students['Dev'],
            'reason' => 'Dentist', 'submitted_by_type' => 'student', 'status' => 'pending',
        ]);

        $this->postJson("/api/admin/class-sessions/{$this->session->id}/attendance", ['entries' => $this->entries([
            'Ana' => ['present'], 'Ben' => ['late'], 'Cara' => ['excused', 'Family emergency'], 'Dev' => ['excused'],
        ])], $headers)
            ->assertCreated()
            ->assertJsonPath('can_take', false)
            ->assertJsonPath('summary.attended', 2)
            ->assertJsonPath('summary.excused_pending', 2)
            ->assertJsonPath('summary.rate', 100)
            ->assertJsonPath('roster.2.excuse.submitted_by_type', 'staff')
            ->assertJsonPath('roster.3.excuse.reason', 'Dentist');

        $this->assertNotNull($this->session->fresh()->attendance_taken_at);
        $this->postJson("/api/admin/class-sessions/{$this->session->id}/attendance", ['entries' => $this->entries([
            'Ana' => ['absent'], 'Ben' => ['absent'], 'Cara' => ['absent'], 'Dev' => ['absent'],
        ])], $headers)->assertStatus(409);
        $this->assertSame('present', DB::table('session_attendances')->where('student_id', $this->students['Ana'])->value('status'));
    }

    public function test_every_student_must_be_marked_and_staff_excuses_need_a_reason(): void
    {
        $headers = $this->signedInAs($this->teacher);
        $url = "/api/admin/class-sessions/{$this->session->id}/attendance";

        $this->postJson($url, ['entries' => $this->entries(['Ana' => ['present']])], $headers)
            ->assertJsonValidationErrors(['entries']);
        $this->postJson($url, ['entries' => $this->entries([
            'Ana' => ['present'], 'Ben' => ['present'], 'Cara' => ['present'], 'Dev' => ['excused'],
        ])], $headers)->assertJsonValidationErrors(['entries']);

        $this->assertNull($this->session->fresh()->attendance_taken_at);
    }

    public function test_attendance_cannot_be_taken_before_the_session_starts_or_when_cancelled(): void
    {
        $headers = $this->signedInAs($this->teacher);
        $marks = ['entries' => $this->entries(['Ana' => ['present'], 'Ben' => ['present'], 'Cara' => ['present'], 'Dev' => ['present']])];

        Carbon::setTestNow('2026-11-16 10:59:00');
        $this->postJson("/api/admin/class-sessions/{$this->session->id}/attendance", $marks, $headers)->assertStatus(409);

        Carbon::setTestNow('2026-11-16 11:30:00');
        $this->session->update(['status' => 'cancelled']);
        $this->postJson("/api/admin/class-sessions/{$this->session->id}/attendance", $marks, $headers)->assertStatus(409);
    }

    public function test_other_teachers_cannot_see_or_take_attendance(): void
    {
        $colleague = $this->signedInAs($this->staffMember('teacher'));

        $this->getJson("/api/admin/class-sessions/{$this->session->id}/attendance", $colleague)->assertNotFound();
        $this->postJson("/api/admin/class-sessions/{$this->session->id}/attendance", ['entries' => []], $colleague)->assertNotFound();
    }

    public function test_excuse_review_is_final_and_rejection_counts_against_the_rate(): void
    {
        $headers = $this->signedInAs($this->teacher);
        $this->postJson("/api/admin/class-sessions/{$this->session->id}/attendance", ['entries' => $this->entries([
            'Ana' => ['present'], 'Ben' => ['absent'], 'Cara' => ['excused', 'Sick'], 'Dev' => ['excused', 'Travel'],
        ])], $headers)->assertCreated();
        $excuses = SessionExcuse::orderBy('id')->get();

        $this->patchJson("/api/admin/session-excuses/{$excuses[0]->id}/review", ['decision' => 'accepted'], $headers)->assertOk();
        $this->patchJson("/api/admin/session-excuses/{$excuses[1]->id}/review", ['decision' => 'rejected', 'review_note' => 'No notice given'], $headers)
            ->assertOk()
            ->assertJsonPath('summary.excused_accepted', 1)
            ->assertJsonPath('summary.excused_rejected', 1)
            ->assertJsonPath('summary.counted', 3)
            ->assertJsonPath('summary.rate', 33)
            ->assertJsonPath('roster.3.excuse.review_note', 'No notice given');

        $this->patchJson("/api/admin/session-excuses/{$excuses[1]->id}/review", ['decision' => 'accepted'], $headers)->assertStatus(409);
        $this->patchJson("/api/admin/session-excuses/{$excuses[0]->id}/review", ['decision' => 'rejected'], $this->signedInAs($this->staffMember('teacher')))->assertNotFound();
    }

    public function test_a_session_with_attendance_cannot_be_cancelled_or_moved(): void
    {
        $this->session->update(['attendance_taken_at' => now()]);
        $admin = $this->signedInAs($this->staffMember('admin'));

        $this->patchJson("/api/admin/class-sessions/{$this->session->id}/status", ['status' => 'cancelled'], $admin)->assertStatus(409);
        $this->putJson("/api/admin/class-sessions/{$this->session->id}", [], $admin)->assertStatus(409);
    }

    public function test_session_list_shows_attendance_and_pending_excuse_counts(): void
    {
        $headers = $this->signedInAs($this->teacher);
        $this->postJson("/api/admin/class-sessions/{$this->session->id}/attendance", ['entries' => $this->entries([
            'Ana' => ['present'], 'Ben' => ['late'], 'Cara' => ['absent'], 'Dev' => ['excused', 'Sick'],
        ])], $headers)->assertCreated();

        $this->getJson('/api/admin/class-sessions', $headers)
            ->assertJsonPath('data.0.attendance_taken', true)
            ->assertJsonPath('data.0.recorded_count', 4)
            ->assertJsonPath('data.0.attended_count', 2)
            ->assertJsonPath('data.0.pending_excuses_count', 1);
    }

    public function test_rate_leaves_out_pending_and_accepted_excuses(): void
    {
        $summary = AttendanceRate::summarize([
            ['status' => 'present', 'excuse_status' => null],
            ['status' => 'late', 'excuse_status' => null],
            ['status' => 'excused', 'excuse_status' => 'pending'],
            ['status' => 'excused', 'excuse_status' => 'accepted'],
        ]);

        $this->assertSame(100, $summary['rate']);
        $this->assertSame(['attended' => 2, 'counted' => 2], ['attended' => $summary['attended'], 'counted' => $summary['counted']]);
        $this->assertNull(AttendanceRate::summarize([])['rate']);
    }
}
