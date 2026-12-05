<?php

namespace App\Http\Controllers\Api;

use App\Attendance\AttendancePolicy;
use App\Attendance\AttendanceRate;
use App\Http\Controllers\Controller;
use App\Models\ClassSession;
use App\Models\SessionAttendance;
use App\Models\SessionExcuse;
use App\Models\TenantAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    public function __construct(private AttendancePolicy $policy) {}

    /**
     * The session's roster with any saved attendance and excuses.
     */
    public function show(Request $request, int $sessionId): JsonResponse
    {
        $staff = $request->attributes->get('tenant_admin');
        $session = $this->findSession($request, $sessionId);

        if ($session === null || ! $this->policy->canManageSession($staff, $session)) {
            return response()->json(['message' => 'Session not found.'], 404);
        }

        return response()->json($this->attendancePayload($session, $staff));
    }

    /**
     * Save attendance for the whole roster at once. Saved attendance is final while editing is switched off.
     */
    public function store(Request $request, int $sessionId): JsonResponse
    {
        $staff = $request->attributes->get('tenant_admin');
        $session = $this->findSession($request, $sessionId);

        if ($session === null || ! $this->policy->canManageSession($staff, $session)) {
            return response()->json(['message' => 'Session not found.'], 404);
        }

        if (! $this->policy->canTakeAttendance($staff, $session)) {
            return response()->json(['message' => $this->cannotTakeReason($session)], 409);
        }

        $roster = $this->roster($session);
        $data = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.student_id' => ['required', 'integer', 'distinct', Rule::in($roster->pluck('id'))],
            'entries.*.status' => ['required', Rule::in(SessionAttendance::STATUSES)],
            'entries.*.note' => ['nullable', 'string', 'max:500'],
            'entries.*.excuse_reason' => ['nullable', 'string', 'max:1000'],
        ], [
            'entries.*.student_id.in' => 'Attendance can only be saved for students enrolled in this class.',
        ]);

        $entries = collect($data['entries'])->keyBy('student_id');
        $missing = $roster->pluck('id')->diff($entries->keys());
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['entries' => ['Mark every student on the roster before saving.']]);
        }

        $excuses = $session->excuses()->get()->keyBy('student_id');
        $needsReason = $entries->filter(fn (array $entry) => $entry['status'] === SessionAttendance::STATUS_EXCUSED
            && ! $excuses->has($entry['student_id']) && blank($entry['excuse_reason'] ?? null));
        if ($needsReason->isNotEmpty()) {
            $names = $roster->whereIn('id', $needsReason->keys())->pluck('full_name')->join(', ');
            throw ValidationException::withMessages(['entries' => ["Add an excuse reason for: {$names}."]]);
        }

        DB::transaction(function () use ($session, $staff, $entries, $excuses) {
            $locked = ClassSession::whereKey($session->id)->lockForUpdate()->first();
            if ($locked->attendance_taken_at !== null) {
                throw ValidationException::withMessages(['entries' => ['Attendance was already taken for this session.']]);
            }

            $now = now();
            foreach ($entries as $studentId => $entry) {
                $excuseId = null;
                if ($entry['status'] === SessionAttendance::STATUS_EXCUSED) {
                    $excuseId = $excuses->get($studentId)?->id ?? SessionExcuse::create([
                        'session_id' => $session->id,
                        'student_id' => $studentId,
                        'reason' => trim($entry['excuse_reason']),
                        'submitted_by_type' => SessionExcuse::SUBMITTED_BY_STAFF,
                        'submitted_by_staff_id' => $staff->id,
                        'status' => SessionExcuse::STATUS_PENDING,
                    ])->id;
                }

                SessionAttendance::create([
                    'session_id' => $session->id,
                    'student_id' => $studentId,
                    'status' => $entry['status'],
                    'note' => filled($entry['note'] ?? null) ? trim($entry['note']) : null,
                    'excuse_id' => $excuseId,
                    'marked_by' => $staff->id,
                    'marked_at' => $now,
                ]);
            }

            $locked->update(['attendance_taken_at' => $now, 'attendance_taken_by' => $staff->id]);
        });

        return response()->json($this->attendancePayload($session->fresh(), $staff), 201);
    }

    /**
     * Accept or reject a pending excuse. The decision is final.
     */
    public function reviewExcuse(Request $request, int $excuseId): JsonResponse
    {
        $staff = $request->attributes->get('tenant_admin');
        $tenantId = $request->attributes->get('tenant')->id;
        $data = $request->validate([
            'decision' => ['required', Rule::in([SessionExcuse::STATUS_ACCEPTED, SessionExcuse::STATUS_REJECTED])],
            'review_note' => ['nullable', 'string', 'max:500'],
        ]);

        $excuse = SessionExcuse::with('session')
            ->whereHas('session', fn ($query) => $query->where('tenant_id', $tenantId))
            ->find($excuseId);

        if ($excuse === null || ! $this->policy->canManageSession($staff, $excuse->session)) {
            return response()->json(['message' => 'Excuse not found.'], 404);
        }

        if (! $this->policy->canReviewExcuse($staff, $excuse)) {
            return response()->json(['message' => 'This excuse was already reviewed. Decisions are final.'], 409);
        }

        $excuse->update([
            'status' => $data['decision'],
            'review_note' => filled($data['review_note'] ?? null) ? trim($data['review_note']) : null,
            'reviewed_by' => $staff->id,
            'reviewed_at' => now(),
        ]);

        return response()->json($this->attendancePayload($excuse->session->fresh(), $staff));
    }

    private function findSession(Request $request, int $sessionId): ?ClassSession
    {
        return ClassSession::where('tenant_id', $request->attributes->get('tenant')->id)->find($sessionId);
    }

    private function cannotTakeReason(ClassSession $session): string
    {
        return match (true) {
            $session->status === ClassSession::STATUS_CANCELLED => 'Attendance can’t be taken for a cancelled session.',
            $session->attendance_taken_at !== null => 'Attendance was already taken for this session. Saved attendance is final.',
            default => 'Attendance can be taken once the session has started.',
        };
    }

    /**
     * Active students enrolled in the session's course, plus anyone already recorded for this session.
     *
     * @return Collection<int, object{id: int, full_name: string, email: string}>
     */
    private function roster(ClassSession $session): Collection
    {
        $courseId = (int) DB::table('classes')->where('id', $session->class_id)->value('course_id');
        $enrolledIds = DB::table('scourses')
            ->join('students', 'students.id', '=', 'scourses.studentId')
            ->where('students.tenant_id', $session->tenant_id)
            ->where('students.is_active', true)
            ->get(['students.id', 'scourses.contents'])
            ->filter(fn ($row) => collect(json_decode($row->contents ?: '[]', true) ?: [])
                ->pluck('courseId')->map(fn ($id) => (int) $id)->contains($courseId))
            ->pluck('id');

        $recordedIds = $session->attendances()->pluck('student_id')->merge($session->excuses()->pluck('student_id'));

        return DB::table('students')
            ->where('tenant_id', $session->tenant_id)
            ->whereIn('id', $enrolledIds->merge($recordedIds)->unique()->values())
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'email']);
    }

    /**
     * @return array<string, mixed>
     */
    private function attendancePayload(ClassSession $session, TenantAdmin $staff): array
    {
        $session->loadMissing(['instructor:id,name', 'attendanceTakenBy:id,name']);
        $class = DB::table('classes')->join('courses', 'classes.course_id', '=', 'courses.id')
            ->where('classes.id', $session->class_id)->first(['classes.class_name', 'courses.title as course_title']);
        $attendances = $session->attendances()->with('excuse')->get()->keyBy('student_id');
        $excuses = $session->excuses()->with(['submittedBy:id,name', 'reviewer:id,name'])->get()->keyBy('student_id');
        $localStart = $session->starts_at->clone()->setTimezone($session->timezone);

        $roster = $this->roster($session)->map(function ($student) use ($attendances, $excuses, $staff, $session) {
            $attendance = $attendances->get($student->id);
            $excuse = $excuses->get($student->id);

            return [
                'student_id' => $student->id,
                'full_name' => $student->full_name,
                'email' => $student->email,
                'attendance' => $attendance ? [
                    'status' => $attendance->status,
                    'note' => $attendance->note,
                    'marked_at' => $attendance->marked_at->toIso8601ZuluString(),
                ] : null,
                'excuse' => $excuse ? [
                    'id' => $excuse->id,
                    'reason' => $excuse->reason,
                    'submitted_by_type' => $excuse->submitted_by_type,
                    'submitted_by_name' => $excuse->submitted_by_type === SessionExcuse::SUBMITTED_BY_STAFF ? $excuse->submittedBy?->name : $student->full_name,
                    'submitted_at' => $excuse->created_at?->toIso8601ZuluString(),
                    'status' => $excuse->status,
                    'review_note' => $excuse->review_note,
                    'reviewed_by_name' => $excuse->reviewer?->name,
                    'reviewed_at' => $excuse->reviewed_at?->toIso8601ZuluString(),
                    'can_review' => $this->policy->canReviewExcuse($staff, $excuse->setRelation('session', $session)),
                ] : null,
            ];
        })->values();

        $records = $attendances->map(fn (SessionAttendance $attendance) => [
            'status' => $attendance->status,
            'excuse_status' => $attendance->excuse?->status,
        ]);

        return [
            'session' => [
                'id' => $session->id,
                'class_name' => $class->class_name ?? 'Unknown class',
                'course_title' => $class->course_title ?? '',
                'instructor_name' => $session->instructor?->name,
                'local_date' => $localStart->format('Y-m-d'),
                'local_start' => $localStart->format('H:i'),
                'local_end' => $session->ends_at->clone()->setTimezone($session->timezone)->format('H:i'),
                'timezone' => $session->timezone,
                'display_status' => $session->displayStatus(),
                'attendance_taken_at' => $session->attendance_taken_at?->toIso8601ZuluString(),
                'attendance_taken_by_name' => $session->attendanceTakenBy?->name,
            ],
            'can_take' => $this->policy->canTakeAttendance($staff, $session),
            'can_edit' => $this->policy->canEditAttendance($staff, $session),
            'cannot_take_reason' => $session->attendance_taken_at === null && ! $this->policy->canTakeAttendance($staff, $session) ? $this->cannotTakeReason($session) : null,
            'summary' => AttendanceRate::summarize($records),
            'roster' => $roster,
        ];
    }
}
