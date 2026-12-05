<?php

namespace App\Attendance;

use App\Models\ClassSession;
use App\Models\SessionExcuse;
use App\Models\TenantAdmin;

/**
 * The single place that decides who may take attendance, change it, and review excuses.
 */
class AttendancePolicy
{
    /**
     * Saved attendance is final. Flip this (or replace it with a time window or role check)
     * to allow edits; every edit is then recorded in session_attendance_changes.
     */
    private const ATTENDANCE_EDITING_ENABLED = false;

    public function canManageSession(TenantAdmin $staff, ClassSession $session): bool
    {
        return ! $staff->isTeacher() || $session->instructor_id === $staff->id;
    }

    public function canTakeAttendance(TenantAdmin $staff, ClassSession $session): bool
    {
        return $this->canManageSession($staff, $session)
            && $session->status === ClassSession::STATUS_SCHEDULED
            && $session->attendance_taken_at === null
            && ! $session->starts_at->isFuture();
    }

    public function canEditAttendance(TenantAdmin $staff, ClassSession $session): bool
    {
        return self::ATTENDANCE_EDITING_ENABLED
            && $this->canManageSession($staff, $session)
            && $session->attendance_taken_at !== null;
    }

    /**
     * Excuse decisions are final for the same reason attendance is.
     */
    public function canReviewExcuse(TenantAdmin $staff, SessionExcuse $excuse): bool
    {
        return $excuse->status === SessionExcuse::STATUS_PENDING
            && $this->canManageSession($staff, $excuse->session);
    }
}
