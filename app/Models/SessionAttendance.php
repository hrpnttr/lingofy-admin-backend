<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SessionAttendance extends Model
{
    public const STATUS_PRESENT = 'present';

    public const STATUS_LATE = 'late';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_EXCUSED = 'excused';

    /**
     * @var list<string>
     */
    public const STATUSES = [self::STATUS_PRESENT, self::STATUS_LATE, self::STATUS_ABSENT, self::STATUS_EXCUSED];

    protected $fillable = ['session_id', 'student_id', 'status', 'note', 'excuse_id', 'marked_by', 'marked_at'];

    protected $casts = ['marked_at' => 'datetime'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(ClassSession::class, 'session_id');
    }

    public function excuse(): BelongsTo
    {
        return $this->belongsTo(SessionExcuse::class, 'excuse_id');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(SessionAttendanceChange::class, 'attendance_id');
    }
}
