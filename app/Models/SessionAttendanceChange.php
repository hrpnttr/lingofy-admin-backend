<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One audited edit of a saved attendance record. Stays empty while attendance editing is switched off.
 */
class SessionAttendanceChange extends Model
{
    public $timestamps = false;

    protected $fillable = ['attendance_id', 'old_status', 'new_status', 'old_note', 'new_note', 'reason', 'changed_by', 'changed_at'];

    protected $casts = ['changed_at' => 'datetime'];

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(SessionAttendance::class, 'attendance_id');
    }
}
