<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SessionExcuse extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const SUBMITTED_BY_STUDENT = 'student';

    public const SUBMITTED_BY_STAFF = 'staff';

    protected $fillable = [
        'session_id', 'student_id', 'reason', 'submitted_by_type', 'submitted_by_staff_id',
        'status', 'reviewed_by', 'reviewed_at', 'review_note',
    ];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(ClassSession::class, 'session_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(TenantAdmin::class, 'submitted_by_staff_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(TenantAdmin::class, 'reviewed_by');
    }
}
