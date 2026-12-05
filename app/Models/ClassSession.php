<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClassSession extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'tenant_id', 'class_id', 'instructor_id', 'starts_at', 'ends_at',
        'timezone', 'meeting_url', 'status', 'cancel_reason', 'attendance_taken_at', 'attendance_taken_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'attendance_taken_at' => 'datetime',
    ];

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(TenantAdmin::class, 'instructor_id');
    }

    public function attendanceTakenBy(): BelongsTo
    {
        return $this->belongsTo(TenantAdmin::class, 'attendance_taken_by');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(SessionAttendance::class, 'session_id');
    }

    public function excuses(): HasMany
    {
        return $this->hasMany(SessionExcuse::class, 'session_id');
    }

    /**
     * Upcoming, ongoing or ended from the session's time; cancelled when an admin or its instructor cancelled it.
     */
    public function displayStatus(): string
    {
        if ($this->status === self::STATUS_CANCELLED) {
            return 'cancelled';
        }

        if ($this->starts_at->isFuture()) {
            return 'upcoming';
        }

        return $this->ends_at->isFuture() ? 'ongoing' : 'ended';
    }
}
