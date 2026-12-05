<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminApiToken;
use App\Models\ClassSession;
use App\Models\TenantAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;

        $staff = TenantAdmin::where('tenant_id', $tenantId)
            ->withCount(['classSessions as upcoming_sessions' => fn ($query) => $query
                ->where('status', ClassSession::STATUS_SCHEDULED)
                ->where('ends_at', '>=', now())])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $staff->map(fn (TenantAdmin $member) => $this->staffPayload($member))]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('tenant_admins', 'email')->where('tenant_id', $tenantId)],
            'role' => ['required', Rule::in(TenantAdmin::ASSIGNABLE_ROLES)],
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ], ['email.unique' => 'This email is already used by another staff member.']);

        $member = TenantAdmin::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'role' => $data['role'],
            'password' => Hash::make($data['password']),
            'is_active' => true,
        ]);

        return response()->json($this->staffPayload($member), 201);
    }

    public function update(Request $request, int $staffId): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;
        $member = TenantAdmin::where('tenant_id', $tenantId)->find($staffId);

        if ($member === null) {
            return response()->json(['message' => 'Staff member not found.'], 404);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('tenant_admins', 'email')->where('tenant_id', $tenantId)->ignore($member->id)],
            'role' => ['sometimes', 'required', Rule::in(TenantAdmin::ASSIGNABLE_ROLES)],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'password' => ['nullable', 'string', 'min:8', 'max:255'],
        ], ['email.unique' => 'This email is already used by another staff member.']);

        $changesAccess = (isset($data['role']) && $data['role'] !== $member->role)
            || (isset($data['is_active']) && $data['is_active'] !== $member->is_active);

        if ($changesAccess && $member->role === TenantAdmin::ROLE_OWNER) {
            return response()->json(['message' => "The organization owner's role and status can't be changed."], 422);
        }

        if ($changesAccess && $member->id === $request->attributes->get('tenant_admin')->id) {
            return response()->json(['message' => "You can't change your own role or deactivate yourself."], 422);
        }

        $member->fill([
            ...collect($data)->only(['name', 'role', 'is_active'])->all(),
            ...(isset($data['email']) ? ['email' => strtolower($data['email'])] : []),
            ...(filled($data['password'] ?? null) ? ['password' => Hash::make($data['password'])] : []),
        ]);

        $signsOut = $member->isDirty(['password', 'role']) || ($member->isDirty('is_active') && ! $member->is_active);
        $member->save();

        if ($signsOut) {
            AdminApiToken::where('tenant_admin_id', $member->id)->delete();
        }

        return response()->json($this->staffPayload($member->loadCount(['classSessions as upcoming_sessions' => fn ($query) => $query
            ->where('status', ClassSession::STATUS_SCHEDULED)
            ->where('ends_at', '>=', now())])));
    }

    /**
     * @return array{id: int, name: string, email: string, role: string, is_active: bool, upcoming_sessions: int, created_at: ?string}
     */
    private function staffPayload(TenantAdmin $member): array
    {
        return [
            'id' => $member->id,
            'name' => $member->name,
            'email' => $member->email,
            'role' => $member->role,
            'is_active' => (bool) $member->is_active,
            'upcoming_sessions' => (int) ($member->upcoming_sessions ?? 0),
            'created_at' => $member->created_at?->toIso8601String(),
        ];
    }
}
