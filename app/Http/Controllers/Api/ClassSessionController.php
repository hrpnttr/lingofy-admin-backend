<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassSession;
use App\Models\SessionAttendance;
use App\Models\SessionExcuse;
use App\Models\TenantAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClassSessionController extends Controller
{
    private const MAX_REPEAT_WEEKS = 26;

    /**
     * Ended sessions stay in the default list for this long while their attendance still needs taking.
     */
    private const AWAITING_ATTENDANCE_DAYS = 14;

    /**
     * Sessions for the organization; teachers only ever see the sessions they teach.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_id' => ['nullable', 'integer'],
            'instructor_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'include_past' => ['nullable', 'boolean'],
        ]);
        $tenantId = $request->attributes->get('tenant')->id;
        $viewer = $request->attributes->get('tenant_admin');

        $query = ClassSession::query()
            ->where('tenant_id', $tenantId)
            ->with('instructor:id,name')
            ->withCount($this->attendanceCounts());

        if ($viewer->isTeacher()) {
            $query->where('instructor_id', $viewer->id);
        } elseif (isset($validated['instructor_id'])) {
            $query->where('instructor_id', $validated['instructor_id']);
        }

        if (isset($validated['class_id'])) {
            $query->where('class_id', $validated['class_id']);
        }

        if (! $request->boolean('include_past')) {
            $query->where(fn ($current) => $current
                ->where('ends_at', '>=', now())
                ->orWhere(fn ($awaiting) => $awaiting
                    ->where('status', ClassSession::STATUS_SCHEDULED)
                    ->whereNull('attendance_taken_at')
                    ->where('ends_at', '>=', now()->subDays(self::AWAITING_ATTENDANCE_DAYS))));
        }

        /** A day of slack either side covers every time zone; the exact cut is made on each session's local date below. */
        if (isset($validated['from'])) {
            $query->where('starts_at', '>=', Carbon::parse($validated['from'])->subDay());
        }

        if (isset($validated['to'])) {
            $query->where('starts_at', '<', Carbon::parse($validated['to'])->addDays(2));
        }

        $classes = $this->tenantClasses($tenantId)->keyBy('id');
        $sessions = $query->orderBy('starts_at')->limit(500)->get()
            ->map(fn (ClassSession $session) => $this->sessionPayload($session, $classes))
            ->filter(fn (array $session) => (! isset($validated['from']) || $session['local_date'] >= $validated['from'])
                && (! isset($validated['to']) || $session['local_date'] <= $validated['to']));

        return response()->json(['data' => $sessions->values()]);
    }

    /**
     * Classes and active staff to choose from in the session form.
     */
    public function options(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;

        return response()->json([
            'classes' => $this->tenantClasses($tenantId)->values(),
            'instructors' => TenantAdmin::where('tenant_id', $tenantId)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'role']),
        ]);
    }

    /**
     * Create one dated session, or one per week when repeat_weeks is more than 1.
     */
    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $data = $this->validatedSession($request, $tenantId, [
            'repeat_weeks' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_REPEAT_WEEKS],
        ]);

        $slots = collect(range(0, ($data['repeat_weeks'] ?? 1) - 1))
            ->map(fn (int $week) => $this->sessionSlot($data, $week));

        $this->ensureInstructorIsFree($tenantId, (int) $data['instructor_id'], $slots);

        $sessions = DB::transaction(fn () => $slots->map(fn (array $slot) => ClassSession::create([
            'tenant_id' => $tenantId,
            'class_id' => $data['class_id'],
            'instructor_id' => $data['instructor_id'],
            'starts_at' => $slot['starts_at'],
            'ends_at' => $slot['ends_at'],
            'timezone' => $data['timezone'],
            'meeting_url' => $data['meeting_url'] ?? null,
            'status' => ClassSession::STATUS_SCHEDULED,
        ])));

        $classes = $this->tenantClasses($tenantId)->keyBy('id');

        return response()->json([
            'data' => $sessions->map(fn (ClassSession $session) => $this->sessionPayload($session->load('instructor:id,name')->loadCount($this->attendanceCounts()), $classes))->values(),
        ], 201);
    }

    public function update(Request $request, int $sessionId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $session = ClassSession::where('tenant_id', $tenantId)->find($sessionId);

        if ($session === null) {
            return response()->json(['message' => 'Session not found.'], 404);
        }

        if ($session->attendance_taken_at !== null) {
            return response()->json(['message' => 'Attendance was already taken for this session, so it can no longer be changed.'], 409);
        }

        $data = $this->validatedSession($request, $tenantId);
        $slot = $this->sessionSlot($data, 0);
        $this->ensureInstructorIsFree($tenantId, (int) $data['instructor_id'], collect([$slot]), $session->id);

        $session->update([
            'class_id' => $data['class_id'],
            'instructor_id' => $data['instructor_id'],
            'starts_at' => $slot['starts_at'],
            'ends_at' => $slot['ends_at'],
            'timezone' => $data['timezone'],
            'meeting_url' => $data['meeting_url'] ?? null,
        ]);

        return response()->json($this->sessionPayload($session->load('instructor:id,name')->loadCount($this->attendanceCounts()), $this->tenantClasses($tenantId)->keyBy('id')));
    }

    /**
     * Cancel or restore a single session. Teachers may only change their own sessions.
     */
    public function updateStatus(Request $request, int $sessionId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $viewer = $request->attributes->get('tenant_admin');
        $data = $request->validate([
            'status' => ['required', Rule::in([ClassSession::STATUS_SCHEDULED, ClassSession::STATUS_CANCELLED])],
            'cancel_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $session = ClassSession::where('tenant_id', $tenantId)
            ->when($viewer->isTeacher(), fn ($query) => $query->where('instructor_id', $viewer->id))
            ->find($sessionId);

        if ($session === null) {
            return response()->json(['message' => 'Session not found.'], 404);
        }

        if ($session->attendance_taken_at !== null) {
            return response()->json(['message' => 'Attendance was already taken for this session, so it can no longer be cancelled.'], 409);
        }

        if ($data['status'] === ClassSession::STATUS_SCHEDULED) {
            $this->ensureInstructorIsFree($tenantId, $session->instructor_id, collect([['starts_at' => $session->starts_at, 'ends_at' => $session->ends_at]]), $session->id);
        }

        $session->update([
            'status' => $data['status'],
            'cancel_reason' => $data['status'] === ClassSession::STATUS_CANCELLED ? ($data['cancel_reason'] ?? null) : null,
        ]);

        return response()->json($this->sessionPayload($session->load('instructor:id,name')->loadCount($this->attendanceCounts()), $this->tenantClasses($tenantId)->keyBy('id')));
    }

    /**
     * Counts shown on each session row: students marked, students who attended, and excuses awaiting a decision.
     *
     * @return array<int|string, string|\Closure>
     */
    private function attendanceCounts(): array
    {
        return [
            'attendances as recorded_count',
            'attendances as attended_count' => fn ($query) => $query->whereIn('status', [SessionAttendance::STATUS_PRESENT, SessionAttendance::STATUS_LATE]),
            'excuses as pending_excuses_count' => fn ($query) => $query->where('status', SessionExcuse::STATUS_PENDING),
        ];
    }

    /**
     * @param  array<string, mixed>  $extraRules
     * @return array{class_id: int, instructor_id: int, date: string, start_time: string, end_time: string, timezone: string, meeting_url: ?string, repeat_weeks?: ?int}
     */
    private function validatedSession(Request $request, int $tenantId, array $extraRules = []): array
    {
        $data = $request->validate([
            'class_id' => ['required', 'integer', Rule::in($this->tenantClasses($tenantId)->pluck('id'))],
            'instructor_id' => ['required', 'integer', Rule::exists('tenant_admins', 'id')->where('tenant_id', $tenantId)->where('is_active', true)],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'timezone' => ['required', 'timezone:all'],
            'meeting_url' => ['nullable', 'url:http,https', 'max:2048'],
            ...$extraRules,
        ], [
            'class_id.in' => 'Choose a class from this organization.',
            'instructor_id.exists' => 'Choose an active staff member as the instructor.',
            'end_time.after' => 'The end time must be after the start time.',
        ]);

        return $data;
    }

    /**
     * The UTC start and end of the session in the given week, keeping the local time fixed across daylight-saving changes.
     *
     * @param  array{date: string, start_time: string, end_time: string, timezone: string}  $data
     * @return array{starts_at: Carbon, ends_at: Carbon}
     */
    private function sessionSlot(array $data, int $week): array
    {
        $localDate = Carbon::createFromFormat('Y-m-d', $data['date'], $data['timezone'])->addWeeks($week)->format('Y-m-d');

        return [
            'starts_at' => Carbon::createFromFormat('Y-m-d H:i', "{$localDate} {$data['start_time']}", $data['timezone'])->utc(),
            'ends_at' => Carbon::createFromFormat('Y-m-d H:i', "{$localDate} {$data['end_time']}", $data['timezone'])->utc(),
        ];
    }

    /**
     * @param  Collection<int, array{starts_at: Carbon, ends_at: Carbon}>  $slots
     *
     * @throws ValidationException when the instructor already teaches another scheduled session at that time
     */
    private function ensureInstructorIsFree(int $tenantId, int $instructorId, Collection $slots, ?int $ignoreSessionId = null): void
    {
        foreach ($slots as $slot) {
            $clash = ClassSession::where('tenant_id', $tenantId)
                ->where('instructor_id', $instructorId)
                ->where('status', ClassSession::STATUS_SCHEDULED)
                ->when($ignoreSessionId !== null, fn ($query) => $query->whereKeyNot($ignoreSessionId))
                ->where('starts_at', '<', $slot['ends_at'])
                ->where('ends_at', '>', $slot['starts_at'])
                ->first();

            if ($clash !== null) {
                $when = $clash->starts_at->clone()->setTimezone($clash->timezone)->format('D j M Y, H:i');

                throw ValidationException::withMessages([
                    'instructor_id' => ["This instructor already teaches another session at that time ({$when} {$clash->timezone})."],
                ]);
            }
        }
    }

    /**
     * @return Collection<int, object{id: int, class_name: string, course_id: int, course_title: string}>
     */
    private function tenantClasses(int $tenantId): Collection
    {
        return DB::table('classes')
            ->join('courses', 'classes.course_id', '=', 'courses.id')
            ->where('courses.tenant_id', $tenantId)
            ->orderBy('courses.title')
            ->orderBy('classes.class_name')
            ->get(['classes.id', 'classes.class_name', 'classes.course_id', 'courses.title as course_title']);
    }

    /**
     * @param  Collection<int, object>  $classes
     * @return array<string, mixed>
     */
    private function sessionPayload(ClassSession $session, Collection $classes): array
    {
        $class = $classes->get($session->class_id);
        $localStart = $session->starts_at->clone()->setTimezone($session->timezone);
        $localEnd = $session->ends_at->clone()->setTimezone($session->timezone);

        return [
            'id' => $session->id,
            'class_id' => $session->class_id,
            'class_name' => $class->class_name ?? 'Unknown class',
            'course_id' => $class->course_id ?? null,
            'course_title' => $class->course_title ?? '',
            'instructor_id' => $session->instructor_id,
            'instructor_name' => $session->instructor?->name ?? 'Unknown',
            'starts_at' => $session->starts_at->toIso8601ZuluString(),
            'ends_at' => $session->ends_at->toIso8601ZuluString(),
            'timezone' => $session->timezone,
            'local_date' => $localStart->format('Y-m-d'),
            'local_start' => $localStart->format('H:i'),
            'local_end' => $localEnd->format('H:i'),
            'meeting_url' => $session->meeting_url,
            'status' => $session->status,
            'display_status' => $session->displayStatus(),
            'cancel_reason' => $session->cancel_reason,
            'attendance_taken' => $session->attendance_taken_at !== null,
            'recorded_count' => (int) ($session->recorded_count ?? 0),
            'attended_count' => (int) ($session->attended_count ?? 0),
            'pending_excuses_count' => (int) ($session->pending_excuses_count ?? 0),
        ];
    }
}
