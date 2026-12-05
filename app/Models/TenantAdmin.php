<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TenantAdmin extends Model
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_TEACHER = 'teacher';

    /**
     * Roles an owner or admin can give when adding or editing staff.
     *
     * @var list<string>
     */
    public const ASSIGNABLE_ROLES = [self::ROLE_ADMIN, self::ROLE_TEACHER];

    protected $fillable = ['tenant_id', 'name', 'email', 'password', 'role', 'is_active'];

    protected $hidden = ['password'];

    protected $casts = ['is_active' => 'boolean'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function classSessions(): HasMany
    {
        return $this->hasMany(ClassSession::class, 'instructor_id');
    }

    public function isTeacher(): bool
    {
        return $this->role === self::ROLE_TEACHER;
    }
}
