<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('class_sessions', 'attendance_taken_at')) {
            Schema::table('class_sessions', function (Blueprint $table) {
                $table->timestamp('attendance_taken_at')->nullable()->after('cancel_reason');
                $table->foreignId('attendance_taken_by')->nullable()->after('attendance_taken_at')->constrained('tenant_admins')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('session_excuses')) {
            Schema::create('session_excuses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('session_id')->constrained('class_sessions')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
                $table->string('reason', 1000);
                $table->string('submitted_by_type', 16);
                $table->foreignId('submitted_by_staff_id')->nullable()->constrained('tenant_admins')->nullOnDelete();
                $table->string('status', 16)->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('tenant_admins')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->timestamps();
                $table->unique(['session_id', 'student_id']);
            });
        }

        if (! Schema::hasTable('session_attendances')) {
            Schema::create('session_attendances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('session_id')->constrained('class_sessions')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
                $table->string('status', 16);
                $table->string('note', 500)->nullable();
                $table->foreignId('excuse_id')->nullable()->constrained('session_excuses')->nullOnDelete();
                $table->foreignId('marked_by')->nullable()->constrained('tenant_admins')->nullOnDelete();
                $table->timestamp('marked_at');
                $table->timestamps();
                $table->unique(['session_id', 'student_id']);
            });
        }

        if (! Schema::hasTable('session_attendance_changes')) {
            Schema::create('session_attendance_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('attendance_id')->constrained('session_attendances')->cascadeOnDelete();
                $table->string('old_status', 16);
                $table->string('new_status', 16);
                $table->string('old_note', 500)->nullable();
                $table->string('new_note', 500)->nullable();
                $table->string('reason', 500);
                $table->foreignId('changed_by')->nullable()->constrained('tenant_admins')->nullOnDelete();
                $table->timestamp('changed_at');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('session_attendance_changes');
        Schema::dropIfExists('session_attendances');
        Schema::dropIfExists('session_excuses');

        if (Schema::hasColumn('class_sessions', 'attendance_taken_at')) {
            Schema::table('class_sessions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('attendance_taken_by');
                $table->dropColumn('attendance_taken_at');
            });
        }
    }
};
