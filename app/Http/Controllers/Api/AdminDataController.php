<?php

namespace App\Http\Controllers\Api;

use App\Attendance\AttendanceRate;
use App\Http\Controllers\Controller;
use App\Quiz\QuizQuestionNormalizer;
use App\Quiz\QuizResultGrader;
use App\Quiz\ResponseTypeCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Throwable;

class AdminDataController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;

        return response()->json([
            'students' => DB::table('students')->where('tenant_id', $tenantId)->count(),
            'courses' => DB::table('courses')->where('tenant_id', $tenantId)->count(),
            'published_courses' => DB::table('courses')->where('tenant_id', $tenantId)->where('published', true)->count(),
            'classes' => DB::table('classes')->whereIn('course_id', DB::table('courses')->select('id')->where('tenant_id', $tenantId))->count(),
            'invitations_pending' => 0,
        ]);
    }

    public function students(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:active,inactive'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $tenantId = $request->attributes->get('tenant')->id;
        $query = DB::table('students')->select(['id', 'full_name', 'email', 'phone', 'is_active', 'createdAt'])
            ->where('tenant_id', $tenantId);

        if ($request->filled('q')) {
            $term = trim($request->string('q')->toString());
            $query->where(function ($subquery) use ($term) {
                $subquery->where('full_name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%");
            });
        }

        if (isset($validated['status'])) {
            $query->where('is_active', $validated['status'] === 'active');
        }

        $students = $query->orderByDesc('createdAt')->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20, ['*'], 'page', $validated['page'] ?? 1);

        return response()->json([
            'data' => $students->items(),
            'total' => $students->total(),
            'current_page' => $students->currentPage(),
            'last_page' => $students->lastPage(),
            'per_page' => $students->perPage(),
        ]);
    }

    public function updateStudentStatus(Request $request, int $studentId): JsonResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $tenantId = $request->attributes->get('tenant')->id;
        $student = DB::table('students')->where('tenant_id', $tenantId)->where('id', $studentId)->first(['id']);

        if ($student === null) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        DB::table('students')->where('id', $studentId)->update(['is_active' => $validated['is_active']]);

        return response()->json(DB::table('students')->where('id', $studentId)
            ->first(['id', 'full_name', 'email', 'phone', 'is_active', 'createdAt']));
    }

    public function studentEnrollments(Request $request, int $studentId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        if (! DB::table('students')->where('tenant_id', $tenantId)->where('id', $studentId)->exists()) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        return response()->json(['data' => $this->enrollmentCourses($tenantId, $studentId)]);
    }

    public function enrollStudent(Request $request, int $studentId): JsonResponse
    {
        $validated = $request->validate([
            'course_ids' => ['required', 'array', 'min:1', 'max:50'],
            'course_ids.*' => ['integer', 'distinct'],
        ]);
        $tenantId = $request->attributes->get('tenant')->id;

        $courses = DB::table('courses')->where('tenant_id', $tenantId)
            ->whereIn('id', $validated['course_ids'])->get(['id', 'title']);
        if ($courses->count() !== count($validated['course_ids'])) {
            return response()->json(['message' => 'One or more courses are not available in this organization.'], 422);
        }

        $added = DB::transaction(function () use ($tenantId, $studentId, $courses) {
            $student = DB::table('students')->where('tenant_id', $tenantId)->where('id', $studentId)->lockForUpdate()->first(['id']);
            if ($student === null) {
                return null;
            }

            $enrollment = DB::table('scourses')->where('studentId', $studentId)->first(['id', 'contents']);
            $contents = json_decode($enrollment->contents ?? '[]', true) ?: [];
            $existingIds = collect($contents)->pluck('courseId')->map(fn ($id) => (string) $id);
            $newItems = $courses->reject(fn ($course) => $existingIds->contains((string) $course->id))
                ->map(fn ($course) => ['courseId' => (string) $course->id, 'title' => $course->title])->values();

            if ($newItems->isNotEmpty()) {
                $payload = json_encode([...$contents, ...$newItems->all()]);
                if ($enrollment === null) {
                    DB::table('scourses')->insert(['studentId' => $studentId, 'contents' => $payload, 'createdAt' => now()]);
                } else {
                    DB::table('scourses')->where('id', $enrollment->id)->update(['contents' => $payload]);
                }
            }

            return $newItems->count();
        });

        if ($added === null) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        return response()->json([
            'added' => $added,
            'data' => $this->enrollmentCourses($tenantId, $studentId),
        ]);
    }

    /**
     * Every course in the tenant, flagged with whether the student is already enrolled.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function enrollmentCourses(int $tenantId, int $studentId): Collection
    {
        $contents = json_decode(DB::table('scourses')->where('studentId', $studentId)->value('contents') ?? '[]', true) ?: [];
        $enrolledIds = collect($contents)->pluck('courseId')->map(fn ($id) => (string) $id);

        return DB::table('courses')->where('tenant_id', $tenantId)
            ->orderBy('title')
            ->get(['id', 'title', 'level', 'language', 'price', 'published'])
            ->map(fn ($course) => [
                'id' => $course->id,
                'title' => $course->title,
                'level' => $course->level,
                'language' => $course->language,
                'price' => (float) $course->price,
                'published' => (bool) $course->published,
                'enrolled' => $enrolledIds->contains((string) $course->id),
            ]);
    }

    public function progressReviews(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $students = DB::table('students')->where('tenant_id', $tenantId)
            ->select(['id', 'full_name', 'email', 'createdAt'])->orderBy('full_name')->get();
        $courses = DB::table('courses')->where('tenant_id', $tenantId)->pluck('title', 'id');
        $classes = DB::table('classes')->whereIn('course_id', $courses->keys())
            ->select(['id', 'course_id', 'class_name'])->get();
        $quizzes = DB::table('quizzes')->where('tenant_id', $tenantId)->where('type', 'quiz')
            ->whereIn('class_id', $classes->pluck('id'))
            ->select(['id', 'class_id', 'title'])->get();
        $enrollments = DB::table('scourses')->whereIn('studentId', $students->pluck('id'))
            ->select(['studentId', 'contents'])->get()->keyBy('studentId');
        $quizIds = $quizzes->pluck('id');
        $attempts = DB::table('quizz_results')
            ->join('students', 'quizz_results.studentId', '=', 'students.id')
            ->join('quizzes', 'quizz_results.quiz_id', '=', 'quizzes.id')
            ->where('students.tenant_id', $tenantId)->where('quizzes.tenant_id', $tenantId)
            ->whereIn('quizz_results.quiz_id', $quizIds)
            ->select([
                'quizz_results.id', 'quizz_results.studentId', 'quizz_results.quiz_id',
                'quizz_results.answers', 'quizz_results.score', 'quizz_results.reopened_at', 'quizz_results.createdAt',
                'students.full_name', 'students.email', 'quizzes.title as quiz_title',
                'quizzes.class_id', 'quizzes.contens as quiz_questions',
            ])->orderByDesc('quizz_results.createdAt')->get();

        $classesById = $classes->keyBy('id');
        $attemptsByStudent = $attempts->groupBy('studentId');
        $studentRows = $students->map(function ($student) use ($enrollments, $courses, $classes, $quizzes, $attemptsByStudent) {
            $contents = json_decode($enrollments->get($student->id)->contents ?? '[]', true) ?: [];
            $enrolledCourseIds = collect($contents)->pluck('courseId')->map(fn ($id) => (int) $id)->filter(fn ($id) => $courses->has($id));
            $assignedClasses = $classes->whereIn('course_id', $enrolledCourseIds);
            $assignedQuizzes = $quizzes->whereIn('class_id', $assignedClasses->pluck('id'));
            $studentAttempts = $attemptsByStudent->get($student->id, collect());
            $completedQuizIds = $studentAttempts->pluck('quiz_id')->unique();
            $classNames = $assignedClasses->pluck('class_name')->unique()->values();
            $lastActive = $studentAttempts->first()->createdAt ?? null;

            return [
                'id' => $student->id,
                'full_name' => $student->full_name,
                'email' => $student->email,
                'class_name' => $classNames->join(', ') ?: 'No class enrolled',
                'assigned_tasks' => $assignedQuizzes->count(),
                'completed_tasks' => $completedQuizIds->intersect($assignedQuizzes->pluck('id'))->count(),
                'submission_count' => $studentAttempts->count(),
                'last_active' => $lastActive,
            ];
        });

        $assignedTasks = $studentRows->sum('assigned_tasks');
        $completedTasks = $studentRows->sum('completed_tasks');

        $attendanceRecords = DB::table('session_attendances')
            ->join('class_sessions', 'session_attendances.session_id', '=', 'class_sessions.id')
            ->leftJoin('session_excuses', 'session_attendances.excuse_id', '=', 'session_excuses.id')
            ->where('class_sessions.tenant_id', $tenantId)
            ->get(['session_attendances.student_id', 'class_sessions.class_id', 'session_attendances.status', 'session_excuses.status as excuse_status']);

        $enrolledCourseIdsByStudent = $students->mapWithKeys(function ($student) use ($enrollments) {
            $contents = json_decode($enrollments->get($student->id)->contents ?? '[]', true) ?: [];

            return [$student->id => collect($contents)->pluck('courseId')->map(fn ($id) => (int) $id)->unique()->values()];
        });
        $studentProgress = function (Collection $quizIds, int $courseId, Collection $classIds) use ($students, $enrolledCourseIdsByStudent, $attemptsByStudent, $attendanceRecords): array {
            $scopedAttendance = $attendanceRecords->whereIn('class_id', $classIds);
            $members = $students->filter(fn ($student) => $enrolledCourseIdsByStudent->get($student->id)->contains($courseId))
                ->map(function ($student) use ($attemptsByStudent, $quizIds, $scopedAttendance) {
                    $scopedAttempts = $attemptsByStudent->get($student->id, collect())->whereIn('quiz_id', $quizIds);
                    $attendance = AttendanceRate::summarize($scopedAttendance->where('student_id', $student->id));

                    return [
                        'id' => $student->id,
                        'full_name' => $student->full_name,
                        'email' => $student->email,
                        'assigned_tasks' => $quizIds->count(),
                        'completed_tasks' => $scopedAttempts->pluck('quiz_id')->unique()->count(),
                        'submission_count' => $scopedAttempts->count(),
                        'last_active' => $scopedAttempts->first()->createdAt ?? null,
                        'attendance_rate' => $attendance['rate'],
                        'attendance' => $attendance,
                    ];
                })->values();
            $assigned = $members->sum('assigned_tasks');

            return [
                'quiz_count' => $quizIds->count(),
                'student_count' => $members->count(),
                'submission_count' => $members->sum('submission_count'),
                'on_track' => $members->filter(fn ($student) => $student['assigned_tasks'] > 0 && $student['completed_tasks'] >= $student['assigned_tasks'] * 0.75)->count(),
                'average_completion' => $assigned > 0 ? (int) round(($members->sum('completed_tasks') / $assigned) * 100) : 0,
                'attendance_rate' => AttendanceRate::summarize($scopedAttendance->whereIn('student_id', $members->pluck('id')))['rate'],
                'students' => $members,
            ];
        };

        $quizzesByClass = $quizzes->groupBy('class_id');
        $classGroups = $classes->sortBy('class_name', SORT_NATURAL | SORT_FLAG_CASE)->map(function ($class) use ($courses, $quizzesByClass, $studentProgress) {
            $progress = $studentProgress($quizzesByClass->get($class->id, collect())->pluck('id'), (int) $class->course_id, collect([$class->id]));

            return [
                'id' => $class->id,
                'course_id' => $class->course_id,
                'name' => $class->class_name,
                'course_title' => $courses[$class->course_id] ?? '',
                ...$progress,
            ];
        })->values();

        $courseGroups = $courses->map(function ($title, $courseId) use ($classes, $quizzes, $studentProgress) {
            $courseClassIds = $classes->where('course_id', $courseId)->pluck('id');
            $progress = $studentProgress($quizzes->whereIn('class_id', $courseClassIds)->pluck('id'), (int) $courseId, $courseClassIds);
            unset($progress['students']);

            return [
                'id' => $courseId,
                'title' => $title,
                'class_count' => $courseClassIds->count(),
                ...$progress,
            ];
        })->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return response()->json([
            'summary' => [
                'students' => $studentRows->count(),
                'on_track' => $studentRows->filter(fn ($student) => $student['assigned_tasks'] > 0 && $student['completed_tasks'] >= $student['assigned_tasks'] * 0.75)->count(),
                'submissions' => $attempts->count(),
                'average_completion' => $assignedTasks > 0 ? (int) round(($completedTasks / $assignedTasks) * 100) : 0,
            ],
            'students' => $studentRows->values(),
            'submissions' => $attempts->map(function ($attempt) use ($classesById, $courses) {
                $class = $classesById->get($attempt->class_id);
                $answers = json_decode($attempt->answers ?: '[]', true) ?: [];
                $summary = QuizResultGrader::summarize($answers, (int) $attempt->score);

                return [
                    'id' => $attempt->id,
                    'student_name' => $attempt->full_name,
                    'student_email' => $attempt->email,
                    'quiz_title' => $attempt->quiz_title,
                    'class_id' => $attempt->class_id,
                    'course_id' => $class->course_id ?? null,
                    'class_name' => $class->class_name ?? '',
                    'course_title' => $class ? ($courses[$class->course_id] ?? '') : '',
                    'score' => $summary['score'],
                    'points_earned' => $summary['points_earned'],
                    'points_max' => $summary['points_max'],
                    'pending_review' => $summary['pending_review'],
                    'answers' => $answers,
                    'questions' => json_decode($attempt->quiz_questions ?: '[]', true) ?: [],
                    'submitted_at' => $attempt->createdAt,
                    'reopened_at' => $attempt->reopened_at,
                ];
            })->values(),
            'courses' => $courseGroups,
            'classes' => $classGroups,
        ]);
    }

    public function reopenQuizResult(Request $request, int $resultId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $result = DB::table('quizz_results')
            ->join('students', 'quizz_results.studentId', '=', 'students.id')
            ->join('quizzes', 'quizz_results.quiz_id', '=', 'quizzes.id')
            ->where('quizz_results.id', $resultId)
            ->where('students.tenant_id', $tenantId)
            ->where('quizzes.tenant_id', $tenantId)
            ->first(['quizz_results.id', 'quizz_results.studentId', 'quizz_results.quiz_id', 'quizz_results.reopened_at']);

        if ($result === null) {
            return response()->json(['message' => 'Submission not found.'], 404);
        }

        if ($result->reopened_at !== null) {
            return response()->json(['message' => 'This quiz is already reopened for the student.'], 409);
        }

        $reopenedAt = now();
        DB::table('quizz_results')
            ->where('studentId', $result->studentId)
            ->where('quiz_id', $result->quiz_id)
            ->whereNull('reopened_at')
            ->update(['reopened_at' => $reopenedAt]);

        return response()->json(['id' => $result->id, 'reopened_at' => $reopenedAt->toDateTimeString()]);
    }

    public function createStudent(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('students', 'email')->where('tenant_id', $tenantId)],
            'phone' => ['required', 'string', 'max:40'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);

        try {
            $id = DB::table('students')->insertGetId([
                'tenant_id' => $tenantId,
                'full_name' => $data['full_name'],
                'email' => strtolower($data['email']),
                'phone' => $data['phone'],
                'password' => password_hash($data['password'], PASSWORD_DEFAULT),
                'createdAt' => now(),
            ]);
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                return response()->json(['message' => 'This email is already used in the organization.'], 409);
            }
            throw $exception;
        }

        return response()->json(DB::table('students')->select(['id', 'full_name', 'email', 'phone', 'createdAt'])->where('id', $id)->first(), 201);
    }

    public function courses(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $query = DB::table('courses')->where('tenant_id', $tenantId);
        if ($request->filled('q')) {
            $query->where('title', 'like', '%'.trim($request->string('q')->toString()).'%');
        }

        return response()->json(['data' => $query->orderByDesc('createdAt')->limit(200)->get()]);
    }

    public function classes(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $query = DB::table('classes')
            ->join('courses', 'classes.course_id', '=', 'courses.id')
            ->where('courses.tenant_id', $tenantId)
            ->select([
                'classes.id',
                'classes.course_id',
                'classes.class_name',
                'classes.description',
                'classes.materials',
                'classes.created_at',
                'courses.title as course_title',
            ]);

        if ($request->filled('q')) {
            $term = trim($request->string('q')->toString());
            $query->where(function ($subquery) use ($term) {
                $subquery->where('classes.class_name', 'like', "%{$term}%")
                    ->orWhere('courses.title', 'like', "%{$term}%");
            });
        }

        return response()->json(['data' => $query->orderByDesc('classes.id')->limit(200)->get()]);
    }

    public function quizzes(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $data = DB::table('quizzes')
            ->join('classes', 'quizzes.class_id', '=', 'classes.id')
            ->join('courses', 'classes.course_id', '=', 'courses.id')
            ->where('quizzes.tenant_id', $tenantId)
            ->where('courses.tenant_id', $tenantId)
            ->where('quizzes.type', 'quiz')
            ->select([
                'quizzes.id', 'quizzes.class_id', 'quizzes.title', 'quizzes.description',
                'quizzes.is_active', 'quizzes.updatedAt', 'classes.class_name', 'courses.title as course_title',
            ])
            ->orderByDesc('quizzes.updatedAt')
            ->limit(200)
            ->get();

        return response()->json(['data' => $data]);
    }

    public function updateQuiz(Request $request, int $quizId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);
        $quizQuery = DB::table('quizzes')->where('tenant_id', $tenantId)->whereIn('type', ['quiz', 'placement'])->where('id', $quizId);
        if (! $quizQuery->clone()->exists()) {
            return response()->json(['message' => 'Quiz not found in this organization.'], 404);
        }

        $quizQuery->clone()->update(['is_active' => $data['is_active'], 'updatedAt' => now()]);

        return response()->json($quizQuery->select(['id', 'class_id', 'title', 'is_active', 'updatedAt'])->first());
    }

    public function createClass(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $data = $request->validate([
            'course_id' => ['required', 'integer'],
            'class_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'materials' => ['nullable', 'array'],
        ]);
        $course = DB::table('courses')->where('id', $data['course_id'])->where('tenant_id', $tenantId)->first();
        if (! $course) {
            return response()->json(['message' => 'Course not found in this organization.'], 404);
        }

        $now = now();
        $classId = DB::table('classes')->insertGetId([
            'course_id' => $course->id,
            'class_name' => $data['class_name'],
            'description' => $data['description'] ?? null,
            'materials' => json_encode($data['materials'] ?? []),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(DB::table('classes')
            ->join('courses', 'classes.course_id', '=', 'courses.id')
            ->where('classes.id', $classId)
            ->select([
                'classes.id',
                'classes.course_id',
                'classes.class_name',
                'classes.description',
                'classes.materials',
                'classes.created_at',
                'courses.title as course_title',
            ])->first(), 201);
    }

    public function classContent(Request $request, int $classId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $class = DB::table('classes')
            ->join('courses', 'classes.course_id', '=', 'courses.id')
            ->where('classes.id', $classId)
            ->where('courses.tenant_id', $tenantId)
            ->select([
                'classes.id',
                'classes.course_id',
                'classes.class_name',
                'classes.description',
                'classes.materials',
                'courses.title as course_title',
            ])->first();

        if (! $class) {
            return response()->json(['message' => 'Class not found in this organization.'], 404);
        }

        $class->materials = array_values(array_filter(
            json_decode($class->materials ?: '[]', true) ?: [],
            fn ($material): bool => ! is_array($material)
                || ($material['type'] ?? null) !== 'video'
                || ! empty($material['url'])
                || ! empty($material['link']),
        ));
        $class->materials = array_map(fn ($material) => is_array($material) && ! empty($material['fileKey'])
            ? [...$material, 'url' => $this->materialFileUrl($material)]
            : $material, $class->materials);
        $quiz = DB::table('quizzes')
            ->where('class_id', $classId)
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();

        if ($quiz) {
            $quiz->contens = json_decode($quiz->contens ?: '[]', true) ?: [];
        }

        return response()->json(['class' => $class, 'quiz' => $quiz]);
    }

    public function updateClass(Request $request, int $classId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $class = DB::table('classes')
            ->where('id', $classId)
            ->whereIn('course_id', DB::table('courses')->select('id')->where('tenant_id', $tenantId))
            ->first();

        if (! $class) {
            return response()->json(['message' => 'Class not found in this organization.'], 404);
        }

        $data = $request->validate([
            'class_name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'materials' => ['sometimes', 'array', 'max:50'],
            'materials.*' => ['array'],
            'materials.*.title' => ['required_with:materials', 'string', 'max:255'],
            'materials.*.type' => ['required_with:materials', 'in:video,pdf,link,image,document'],
            'materials.*.fileName' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9][A-Za-z0-9._ -]*$/'],
            'materials.*.fileKey' => ['nullable', 'string', 'max:500'],
            'materials.*.url' => ['nullable', 'string', 'max:4000'],
            'materials.*.link' => ['nullable', 'url', 'max:2000'],
        ]);

        $existingMaterials = json_decode($class->materials ?: '[]', true) ?: [];
        $existingFiles = collect($existingMaterials)
            ->filter(fn ($material): bool => is_array($material) && ! empty($material['fileKey']))
            ->keyBy('fileKey');
        $removedFileKeys = [];

        if (array_key_exists('materials', $data)) {
            foreach ($data['materials'] as &$material) {
                if (! empty($material['fileKey'])) {
                    $stored = $existingFiles->get($material['fileKey'])
                        ?? ClassMaterialUploadController::verifiedNewFile(
                            $material['fileKey'],
                            ClassMaterialUploadController::tenantFolder($request->attributes->get('tenant')),
                            $classId,
                        );
                    $material = [
                        'title' => $material['title'],
                        ...collect($stored)->only(['fileKey', 'fileName', 'type', 'mimeType', 'size'])->all(),
                    ];

                    continue;
                }
                if (in_array($material['type'] ?? null, ['image', 'document'], true)) {
                    return response()->json(['message' => 'Pictures and documents must be uploaded as files.'], 422);
                }
                if (! empty($material['url']) && filter_var($material['url'], FILTER_VALIDATE_URL) === false) {
                    return response()->json(['message' => 'Enter a valid material URL.'], 422);
                }
                if (empty($material['url']) && ! empty($material['link'])) {
                    $material['url'] = $material['link'];
                }
                unset($material['link']);
                if (empty($material['fileName']) && empty($material['url'])) {
                    return response()->json(['message' => 'Each material needs a file name or URL.'], 422);
                }
                if (($material['type'] ?? null) === 'video' && empty($material['url'])) {
                    return response()->json(['message' => 'Video materials must use a video link.'], 422);
                }
                if (! empty($material['url']) && ! in_array(parse_url($material['url'], PHP_URL_SCHEME), ['http', 'https'], true)) {
                    return response()->json(['message' => 'Material URLs must use HTTP or HTTPS.'], 422);
                }
            }
            unset($material);

            $keptFileKeys = collect($data['materials'])->pluck('fileKey')->filter()->all();
            $removedFileKeys = $existingFiles->keys()->diff($keptFileKeys)->values()->all();
            $quizMaterials = array_values(array_filter($existingMaterials, fn ($material): bool => is_array($material) && ($material['type'] ?? null) === 'quiz'));
            $data['materials'] = json_encode(array_merge($data['materials'], $quizMaterials));
        }

        $data['updated_at'] = now();
        DB::table('classes')->where('id', $classId)->update($data);

        if ($removedFileKeys !== []) {
            try {
                Storage::disk(ClassMaterialUploadController::DISK)->delete($removedFileKeys);
            } catch (Throwable $exception) {
                Log::warning('Removed class material files could not be deleted from storage.', ['class_id' => $classId, 'keys' => $removedFileKeys, 'error' => $exception->getMessage()]);
            }
        }

        return $this->classContent($request, $classId);
    }

    public function saveClassQuiz(Request $request, int $classId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $class = DB::table('classes')
            ->where('id', $classId)
            ->whereIn('course_id', DB::table('courses')->select('id')->where('tenant_id', $tenantId))
            ->first();

        if (! $class) {
            return response()->json(['message' => 'Class not found in this organization.'], 404);
        }

        $quizValues = [...$this->validatedQuizValues($request, $tenantId), 'type' => 'quiz'];
        $existingQuiz = DB::table('quizzes')
            ->where('class_id', $classId)
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();

        if ($existingQuiz) {
            DB::table('quizzes')->where('id', $existingQuiz->id)->update($quizValues);
            $quizId = $existingQuiz->id;
        } else {
            $quizValues['class_id'] = $classId;
            $quizValues['tenant_id'] = $tenantId;
            $quizValues['createdAt'] = now();
            $quizId = DB::table('quizzes')->insertGetId($quizValues);
        }

        $materials = json_decode($class->materials ?: '[]', true) ?: [];
        $materials = array_values(array_filter($materials, fn ($material): bool => ! is_array($material) || ($material['type'] ?? null) !== 'quiz'));
        $materials[] = ['title' => $quizValues['title'], 'type' => 'quiz'];
        DB::table('classes')->where('id', $classId)->update(['materials' => json_encode($materials), 'updated_at' => now()]);

        return response()->json(['id' => $quizId, 'title' => $quizValues['title'], 'class_id' => $classId]);
    }

    public function placementTests(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $attemptCounts = DB::table('quizz_results')
            ->join('quizzes', 'quizz_results.quiz_id', '=', 'quizzes.id')
            ->where('quizzes.tenant_id', $tenantId)
            ->where('quizzes.type', 'placement')
            ->groupBy('quizz_results.quiz_id')
            ->pluck(DB::raw('count(*)'), 'quizz_results.quiz_id');
        $tests = DB::table('quizzes')
            ->where('tenant_id', $tenantId)
            ->where('type', 'placement')
            ->whereNull('class_id')
            ->select(['id', 'title', 'description', 'contens', 'is_active', 'updatedAt'])
            ->orderBy('title')
            ->get()
            ->map(fn ($test): array => [
                'id' => $test->id,
                'title' => $test->title,
                'description' => $test->description,
                'question_count' => count(json_decode($test->contens ?: '[]', true) ?: []),
                'attempt_count' => (int) ($attemptCounts[$test->id] ?? 0),
                'is_active' => $test->is_active,
                'updatedAt' => $test->updatedAt,
            ]);

        return response()->json(['data' => $tests]);
    }

    public function placementTest(Request $request, int $placementTestId): JsonResponse
    {
        $test = $this->placementTestQuery($request, $placementTestId)->first();
        if (! $test) {
            return response()->json(['message' => 'Placement test not found in this organization.'], 404);
        }
        $test->contens = json_decode($test->contens ?: '[]', true) ?: [];

        return response()->json(['data' => $test]);
    }

    public function createPlacementTest(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $values = $this->validatedQuizValues($request, $tenantId);
        $id = DB::table('quizzes')->insertGetId([
            ...$values,
            'tenant_id' => $tenantId,
            'class_id' => null,
            'type' => 'placement',
            'is_active' => true,
            'createdAt' => now(),
        ]);

        return response()->json(['id' => $id, 'title' => $values['title']], 201);
    }

    public function updatePlacementTest(Request $request, int $placementTestId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        if (! $this->placementTestQuery($request, $placementTestId)->exists()) {
            return response()->json(['message' => 'Placement test not found in this organization.'], 404);
        }
        $values = $this->validatedQuizValues($request, $tenantId);
        $this->placementTestQuery($request, $placementTestId)->update($values);

        return response()->json(['id' => $placementTestId, 'title' => $values['title']]);
    }

    public function createCourse(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'level' => ['required', 'in:beginner,intermediate,advanced,A1,A2,B1,B2,C1,C2'],
            'language' => ['required', 'string', 'max:80'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'durationHours' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'tags' => ['nullable', 'array'],
        ]);
        $now = now();
        $id = DB::table('courses')->insertGetId([
            'tenant_id' => $request->attributes->get('tenant')->id,
            'title' => $data['title'],
            'description' => $data['description'],
            'level' => $data['level'],
            'language' => $data['language'],
            'price' => $data['price'] ?? 0,
            'durationHours' => $data['durationHours'] ?? 0,
            'tags' => json_encode($data['tags'] ?? []),
            'published' => false,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return response()->json(DB::table('courses')->where('id', $id)->first(), 201);
    }

    public function updateCourse(Request $request, int $courseId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $course = DB::table('courses')->where('tenant_id', $tenantId)->where('id', $courseId)->first();
        if (! $course) {
            return response()->json(['message' => 'Course not found.'], 404);
        }

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'string', 'max:10000'],
            'level' => ['sometimes', 'in:beginner,intermediate,advanced,A1,A2,B1,B2,C1,C2'],
            'language' => ['sometimes', 'string', 'max:80'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'durationHours' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'tags' => ['sometimes', 'array'],
            'published' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['tags'])) {
            $data['tags'] = json_encode($data['tags']);
        }
        $data['updatedAt'] = now();
        DB::table('courses')->where('tenant_id', $tenantId)->where('id', $courseId)->update($data);

        return response()->json(DB::table('courses')->where('tenant_id', $tenantId)->where('id', $courseId)->first());
    }

    public function responseTypes(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $usage = [];
        DB::table('quizzes')->where('tenant_id', $tenantId)->pluck('contens')->each(function (?string $contents) use (&$usage): void {
            foreach (json_decode($contents ?: '[]', true) ?: [] as $question) {
                $typeId = (int) ($question['response_type_id'] ?? 0);
                $usage[$typeId] = ($usage[$typeId] ?? 0) + 1;
            }
        });

        return response()->json([
            'data' => $this->tenantResponseTypes($tenantId)
                ->map(fn (array $type): array => [...$type, 'question_count' => $usage[$type['id']] ?? 0])
                ->values(),
            'base_types' => collect(ResponseTypeCatalog::baseTypes())
                ->map(fn (string $baseType): array => ['base_type' => $baseType, ...ResponseTypeCatalog::definition($baseType)])
                ->values(),
        ]);
    }

    public function createResponseType(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $this->tenantResponseTypes($tenantId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('tenant_quiz_response_types', 'name')->where('tenant_id', $tenantId)],
            'base_type' => ['required', Rule::in(ResponseTypeCatalog::baseTypes())],
            'settings' => ['nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (DB::table('tenant_quiz_response_types')->where('tenant_id', $tenantId)->count() >= 40) {
            return response()->json(['message' => 'An organization can have up to 40 response types.'], 422);
        }

        $id = DB::table('tenant_quiz_response_types')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => trim($data['name']),
            'base_type' => $data['base_type'],
            'settings' => json_encode(ResponseTypeCatalog::normalizeSettings($data['base_type'], $data['settings'] ?? [])),
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => (int) DB::table('tenant_quiz_response_types')->where('tenant_id', $tenantId)->max('sort_order') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(ResponseTypeCatalog::present(DB::table('tenant_quiz_response_types')->where('id', $id)->first()), 201);
    }

    /**
     * Update a response type's name, validation settings or availability.
     *
     * The base type is fixed after creation so existing questions keep their meaning,
     * and question content stored on quizzes is never rewritten here.
     */
    public function updateResponseType(Request $request, int $responseTypeId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $responseType = DB::table('tenant_quiz_response_types')->where('tenant_id', $tenantId)->where('id', $responseTypeId)->first();
        if (! $responseType) {
            return response()->json(['message' => 'Response type not found in this organization.'], 404);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('tenant_quiz_response_types', 'name')->where('tenant_id', $tenantId)->ignore($responseTypeId)],
            'settings' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $values = ['updated_at' => now()];
        if (array_key_exists('name', $data)) {
            $values['name'] = trim($data['name']);
        }
        if (array_key_exists('settings', $data)) {
            $values['settings'] = json_encode(ResponseTypeCatalog::normalizeSettings($responseType->base_type, $data['settings'] ?? []));
        }
        if (array_key_exists('is_active', $data)) {
            $values['is_active'] = $data['is_active'];
        }
        DB::table('tenant_quiz_response_types')->where('id', $responseTypeId)->update($values);

        return response()->json(ResponseTypeCatalog::present(DB::table('tenant_quiz_response_types')->where('id', $responseTypeId)->first()));
    }

    public function gradeQuizResult(Request $request, int $resultId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $data = $request->validate([
            'grades' => ['required', 'array', 'min:1', 'max:40'],
            'grades.*.question_index' => ['required', 'integer', 'min:0'],
            'grades.*.points' => ['required', 'integer', 'min:0'],
        ]);

        $result = DB::table('quizz_results')
            ->join('students', 'quizz_results.studentId', '=', 'students.id')
            ->where('students.tenant_id', $tenantId)
            ->where('quizz_results.id', $resultId)
            ->select(['quizz_results.id', 'quizz_results.answers', 'quizz_results.score'])
            ->first();
        if (! $result) {
            return response()->json(['message' => 'Submission not found in this organization.'], 404);
        }

        $pointsByQuestionIndex = collect($data['grades'])->mapWithKeys(fn (array $grade): array => [(int) $grade['question_index'] => (int) $grade['points']])->all();
        try {
            $answers = QuizResultGrader::applyGrades(json_decode($result->answers ?: '[]', true) ?: [], $pointsByQuestionIndex);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $summary = QuizResultGrader::summarize($answers, (int) $result->score);
        DB::table('quizz_results')->where('id', $resultId)->update([
            'answers' => json_encode($answers),
            'score' => $summary['score'],
            'updatedAt' => now(),
        ]);

        return response()->json(['id' => $resultId, 'answers' => $answers, ...$summary]);
    }

    /**
     * The tenant's Form Builder response types, giving a new tenant the seven standard types first.
     *
     * @return Collection<int, array{id: int, name: string, base_type: string, input_control: string, input_label: string, grading_mode: string, settings: array<string, mixed>, is_active: bool, sort_order: int}>
     */
    /**
     * A 30-minute link staff can use to open an uploaded material, or null when storage can't sign one.
     * The content type comes from the file's extension, whatever the upload claimed.
     *
     * @param  array{fileKey: string, fileName?: string}  $material
     */
    private function materialFileUrl(array $material): ?string
    {
        $extension = strtolower(pathinfo($material['fileKey'], PATHINFO_EXTENSION));
        $mime = ClassMaterialUploadController::ALLOWED_FILES[$extension]['mime'] ?? 'application/octet-stream';
        $fileName = str_replace('"', '', $material['fileName'] ?? basename($material['fileKey']));

        try {
            return Storage::disk(ClassMaterialUploadController::DISK)->temporaryUrl($material['fileKey'], now()->addMinutes(30), [
                'ResponseContentType' => $mime,
                'ResponseContentDisposition' => "inline; filename=\"{$fileName}\"",
            ]);
        } catch (Throwable) {
            return null;
        }
    }

    private function placementTestQuery(Request $request, int $placementTestId): Builder
    {
        return DB::table('quizzes')
            ->where('tenant_id', $request->attributes->get('tenant')->id)
            ->where('type', 'placement')
            ->whereNull('class_id')
            ->where('id', $placementTestId);
    }

    /**
     * Validate a quiz or placement test body and normalize its questions.
     *
     * @return array{title: string, description: ?string, contens: string, updatedAt: Carbon}
     *
     * @throws HttpResponseException when a question is invalid
     */
    private function validatedQuizValues(Request $request, int $tenantId): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'contens' => ['required', 'array', 'min:1', 'max:40'],
            'contens.*' => ['array'],
        ]);

        $responseTypesById = $this->tenantResponseTypes($tenantId)->keyBy('id')->all();
        $normalized = (new QuizQuestionNormalizer($responseTypesById))->normalize($data['contens']);
        if ($normalized['errors'] !== []) {
            throw new HttpResponseException(response()->json([
                'message' => 'Some questions need attention before the quiz can be saved.',
                'errors' => $normalized['errors'],
            ], 422));
        }

        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'contens' => json_encode($normalized['questions']),
            'updatedAt' => now(),
        ];
    }

    private function tenantResponseTypes(int $tenantId): Collection
    {
        $query = fn () => DB::table('tenant_quiz_response_types')->where('tenant_id', $tenantId)->orderBy('sort_order')->orderBy('id')->get();
        $rows = $query();

        if ($rows->isEmpty()) {
            $now = now();
            DB::table('tenant_quiz_response_types')->insertOrIgnore(array_map(
                fn (array $row): array => [...$row, 'tenant_id' => $tenantId, 'created_at' => $now, 'updated_at' => $now],
                ResponseTypeCatalog::defaultRows(),
            ));
            $rows = $query();
        }

        return $rows->filter(fn (object $row): bool => ResponseTypeCatalog::exists($row->base_type))
            ->map(fn (object $row): array => ResponseTypeCatalog::present($row))
            ->values();
    }
}
