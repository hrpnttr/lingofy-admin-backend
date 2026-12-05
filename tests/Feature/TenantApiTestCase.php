<?php

namespace Tests\Feature;

use App\Models\AdminApiToken;
use App\Models\TenantAdmin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Builds the few tables the admin API needs in in-memory SQLite.
 *
 * The real migrations alter legacy tables created by the student API, so they cannot run on an empty test database.
 */
abstract class TenantApiTestCase extends TestCase
{
    protected int $tenantId;

    protected int $otherTenantId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('These tests create tables and must only run against in-memory SQLite.');
        }

        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('primary_color', 7)->default('#2563EB');
            $table->string('logo_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('tenant_admins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('role', 32)->default('owner');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'email']);
        });
        Schema::create('admin_api_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_admin_id');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
        });
        Schema::create('classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id');
            $table->string('class_name');
        });
        Schema::create('class_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('class_id');
            $table->foreignId('instructor_id');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('timezone', 64);
            $table->string('meeting_url', 2048)->nullable();
            $table->string('status', 16)->default('scheduled');
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamp('attendance_taken_at')->nullable();
            $table->foreignId('attendance_taken_by')->nullable();
            $table->timestamps();
        });
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('full_name');
            $table->string('email');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('scourses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('studentId');
            $table->json('contents');
        });
        Schema::create('session_excuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id');
            $table->foreignId('student_id');
            $table->string('reason', 1000);
            $table->string('submitted_by_type', 16);
            $table->foreignId('submitted_by_staff_id')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'student_id']);
        });
        Schema::create('session_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id');
            $table->foreignId('student_id');
            $table->string('status', 16);
            $table->string('note', 500)->nullable();
            $table->foreignId('excuse_id')->nullable();
            $table->foreignId('marked_by')->nullable();
            $table->timestamp('marked_at');
            $table->timestamps();
            $table->unique(['session_id', 'student_id']);
        });

        $this->tenantId = DB::table('tenants')->insertGetId(['name' => 'Lingofy', 'slug' => 'lingofy']);
        $this->otherTenantId = DB::table('tenants')->insertGetId(['name' => 'Other School', 'slug' => 'other']);
    }

    protected function staffMember(string $role, array $attributes = []): TenantAdmin
    {
        return TenantAdmin::create([
            'tenant_id' => $this->tenantId,
            'name' => ucfirst($role).' '.fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'password' => Hash::make('password123'),
            'role' => $role,
            'is_active' => true,
            ...$attributes,
        ]);
    }

    /**
     * @return array{Authorization: string}
     */
    protected function signedInAs(TenantAdmin $member): array
    {
        $plainToken = bin2hex(random_bytes(32));
        AdminApiToken::create([
            'tenant_admin_id' => $member->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addHour(),
        ]);

        return ['Authorization' => "Bearer {$plainToken}"];
    }

    protected function classInTenant(int $tenantId, string $className = 'English Beginner Class'): int
    {
        $courseId = DB::table('courses')->insertGetId(['tenant_id' => $tenantId, 'title' => 'English Beginner Course']);

        return DB::table('classes')->insertGetId(['course_id' => $courseId, 'class_name' => $className]);
    }

    /**
     * @param  list<int>  $courseIds
     */
    protected function enrolledStudent(string $name, array $courseIds, array $attributes = []): int
    {
        $studentId = DB::table('students')->insertGetId([
            'tenant_id' => $this->tenantId,
            'full_name' => $name,
            'email' => fake()->unique()->safeEmail(),
            'is_active' => true,
            ...$attributes,
        ]);
        DB::table('scourses')->insert([
            'studentId' => $studentId,
            'contents' => json_encode(array_map(fn (int $courseId) => ['courseId' => (string) $courseId, 'title' => 'Course'], $courseIds)),
        ]);

        return $studentId;
    }
}
