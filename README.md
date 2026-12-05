# Lingofy Admin API

Separate Laravel API for the `lingofy-admin` web frontend. It has its own Git repository and its own tenant authentication surface. It shares the Lingofy MySQL data store with `lingofy-backend` so admin-created learners and courses are available to the student API.

## Local run

```sh
cd lingofy-admin-backend
PHP_CLI_SERVER_WORKERS=4 php artisan serve --host=127.0.0.1 --port=8081 --no-reload
```

Run it with several workers: the shared MySQL database is remote, so each request takes seconds, and a single-worker server queues them (a sign-in check stuck in the queue makes the admin site report "The admin API is unavailable"). `--no-reload` is required for `PHP_CLI_SERVER_WORKERS`, so restart the server after changing `.env`. The local `.env` needs the existing MySQL connection settings. `ADMIN_API_URL` in the admin frontend should point to `http://127.0.0.1:8081/api`.

## Database and tenants

The additive migration in `database/migrations/` has been applied to the configured `language-learning` MySQL database. It created the tenant and admin-token tables, added tenant ownership to students, staff users, courses, and quizzes, and assigned existing records to the `lingofy` tenant. It also changed student and staff email uniqueness to be per organization. Classes inherit ownership through their course, enrollments through their student, and quiz results through their student and quiz; the student API scopes those related records through these relationships.

The pre-migration backup is stored outside the app repositories at `../private-backups/language-learning-pre-tenant-2026-11-02.sql` with file mode `600`. Keep it private and do not commit it. Rows assigned to `lingofy` by that migration: 86 students, 29 staff users, 4 courses, 4 classes, 6 quizzes, 29 enrollments, and 36 quiz results. On 2026-11-15, 28 placeholder "New Instructor" rows were removed from the legacy `users` table. Admin-site staff are `tenant_admins` accounts (see Roles below).

The first owner account is provisioned as `admin@lingofy.test` for local use. Its temporary password was provided separately and is intentionally not stored in documentation. Replace this placeholder email and password before deployment. For another tenant, create its first owner with:

```sh
php artisan tenant:provision "Lingofy" lingofy owner@example.com "Lingofy Admin"
```

The command securely prompts for an initial password (minimum 12 characters). For each new client, run `tenant:provision` with its display name, unique slug, owner email, and owner name. Existing tenant slugs add an admin to that tenant rather than creating a duplicate. The student UI uses `TENANT_SLUG` to select its tenant; the admin API derives tenant scope from the authenticated admin token.

Standard clients use the shared apps and separate tenant data. Keep shared behavior in the standard code. If a client later needs custom behavior, use a tenant-specific extension folder and add the extension loader when the first concrete feature is designed; no client-specific extension code is active yet.

## API surface

The admin frontend uses browser `fetch` with a bearer token for tenant-scoped data reads and writes. Sign-in calls `/api/admin/login` directly, then sends the short-lived token to the same-origin frontend session bridge. Configure `ADMIN_CORS_ALLOWED_ORIGINS` as a comma-separated list of exact frontend origins. The local example includes `http://127.0.0.1:8002` and `http://localhost:8002`; production must use the deployed HTTPS admin origin.

- `POST /api/admin/login` — organization slug and credentials; returns a short-lived bearer token.
- `GET /api/admin/me`, `POST /api/admin/logout` — current admin session.
- `GET /api/admin/dashboard` — counts scoped to the signed-in tenant.
- `GET|POST /api/admin/students` — list or create a learner for that tenant.
- `GET|POST /api/admin/courses` — list or create a tenant course.
- `PATCH /api/admin/courses/{id}` — update/publish a course owned by that tenant.
- `GET|POST /api/admin/classes` — list classes under tenant-owned courses or create a class for one of those courses.
- `GET /api/admin/quizzes` — list class quizzes for the signed-in tenant, with their class and course names.
- `GET /api/admin/classes/{id}/content`, `PATCH /api/admin/classes/{id}` — read or update class details and materials.
- `PUT /api/admin/classes/{id}/quiz` — create or update the class quiz and attach it to the student-facing class materials.
- `PATCH /api/admin/quizzes/{id}` — activate or deactivate a class quiz or placement test (`is_active`).
- `GET|POST /api/admin/placement-tests`, `GET|PUT /api/admin/placement-tests/{id}` — list, create, read, and update placement tests (`quizzes.type = 'placement'`, no class).
- `GET|POST /api/admin/staff`, `PATCH /api/admin/staff/{id}` — list, add, and update staff accounts (`tenant_admins`).
- `GET /api/admin/class-sessions` — list sessions (filters: `class_id`, `instructor_id`, `from`, `to`, `include_past`). Teachers only get their own.
- `GET /api/admin/class-sessions/options` — classes and active staff for the session form.
- `POST /api/admin/class-sessions`, `PUT /api/admin/class-sessions/{id}` — create (optionally `repeat_weeks`, 1–26) or edit sessions.
- `PATCH /api/admin/class-sessions/{id}/status` — cancel or restore a session.
- `GET|POST /api/admin/class-sessions/{id}/attendance` — read the roster with attendance and excuses, or save attendance for the whole roster at once.
- `PATCH /api/admin/session-excuses/{id}/review` — accept or reject an excuse.

### Roles

`tenant_admins.role` is `owner`, `admin`, or `teacher`. The `tenant.role:owner,admin` middleware (`EnsureTenantAdminRole`) guards every admin endpoint except `me`, `logout`, the session list, session status, attendance, and excuse review. Those remaining endpoints are open to teachers, but limited to sessions they instruct. Staff can't be given the owner role through the API.

### Schedules and attendance

- `class_sessions` holds one row per dated session. `starts_at`/`ends_at` are stored in UTC, along with the chosen IANA `timezone`, so weekly repeats keep the same local time across daylight-saving changes. `status` is `scheduled` or `cancelled`; upcoming, ongoing, and ended are derived from the time. `attendance_taken_at`/`attendance_taken_by` are set when attendance is saved. After that, the session can't be edited or cancelled.
- `session_attendances` has one row per student per session, with `status` set to `present`, `late`, `absent`, or `excused`. An excused row links to its `session_excuses` row through `excuse_id`.
- `session_excuses` has one row per student per session. Students send them through the student API until attendance is taken; staff enter them while taking attendance. `submitted_by_type` is `student` or `staff`, and `status` is `pending`, `accepted`, or `rejected`.
- `session_attendance_changes` is an audit table for attendance edits. It stays empty while editing is disabled.
- The roster is the active students enrolled in the session's course, plus anyone already recorded for that session.
- **Attendance rate** (`App\Attendance\AttendanceRate`):
  - Present and late count as attended.
  - Absent and rejected excuses count against the student.
  - Pending and accepted excuses are left out.
  - Rate = attended ÷ (attended + absent + rejected excuses).
  - The student API repeats this rule for the student Attendance page.
- **Editing is switched off.** `App\Attendance\AttendancePolicy` decides who can take attendance, edit it, and review excuses. To allow edits later, change `ATTENDANCE_EDITING_ENABLED` (or replace it with a time window or role rule) and record each change in `session_attendance_changes`.

Class materials are stored in the existing `classes.materials` JSON column. Admins can add video, PDF, or link materials by URL; the student site renders supported video/PDF URLs and opens links separately. Quiz questions use the existing `quizzes.contens` JSON format so the student quiz flow can display them. The class UI supports one quiz per class, matching the current student experience.

Admin APIs derive tenant scope from the authenticated token. They never accept a tenant ID from the browser as an authorization decision. `lingofy-backend` scopes student-facing course, student, enrollment, class, quiz, and result requests using the `X-Tenant-Slug` header; the student frontend sets this using `TENANT_SLUG`.

## Safety

- Do not run `migrate:fresh`, reset, seed, or roll back the shared database.
- Back up the intended database before applying future migrations.
- Three later migrations were applied to the shared database without a fresh backup, at the owner's request: `add_is_active_to_quizzes_table` (2026-11-13), `create_class_sessions_table` and `create_session_attendance_tables` (2026-11-15). Take a backup before the next schema change.
- Feature tests use in-memory SQLite and build the tables they need in `tests/Feature/TenantApiTestCase.php`, because the real migrations alter legacy tables created by the student API. That base class refuses to run against any other database.
- Keep database credentials in `.env`; do not commit or copy them into notes.
- Student passwords use the current student API's SHA-256 format for compatibility. This needs a coordinated upgrade before production hardening.
- Configure HTTPS, rate limits, secure session cookies, backup/restore, and least-privilege MySQL credentials before deployment.
