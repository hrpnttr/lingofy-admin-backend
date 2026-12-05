<?php

namespace App\Http\Controllers\Api;

use App\Auth\StaffPasswordReset;
use App\Http\Controllers\Controller;
use App\Mail\StaffPasswordResetMail;
use App\Models\AdminApiToken;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tenant_slug' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $tenant = Tenant::where('slug', strtolower($data['tenant_slug']))->where('is_active', true)->first();
        $admin = $tenant
            ? TenantAdmin::where('tenant_id', $tenant->id)->where('email', strtolower($data['email']))->where('is_active', true)->first()
            : null;

        if (! $admin || ! Hash::check($data['password'], $admin->password)) {
            throw ValidationException::withMessages(['email' => ['The organization, email, or password is incorrect.']]);
        }

        $plainToken = bin2hex(random_bytes(32));
        $expiresAt = now()->addHours(12);

        AdminApiToken::create([
            'tenant_admin_id' => $admin->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => $expiresAt,
        ]);

        return response()->json([
            'access_token' => $plainToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            'admin' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email, 'role' => $admin->role],
            'tenant' => $this->tenantPayload($tenant),
        ]);
    }

    /**
     * Emails a reset link once the organization exists and the email belongs to an active staff member
     * in it. Either check failing gets the same message, without saying which part was wrong, and
     * nothing is sent.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tenant_slug' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
        ]);

        $tenant = Tenant::where('slug', strtolower($data['tenant_slug']))->where('is_active', true)->first();
        $staff = $tenant
            ? TenantAdmin::where('tenant_id', $tenant->id)->where('email', strtolower($data['email']))->where('is_active', true)->first()
            : null;

        if (! $staff) {
            throw ValidationException::withMessages(['email' => ['The organization or email is incorrect.']]);
        }

        $resetUrl = rtrim(config('services.admin_site.url'), '/').'/reset-password?token='.urlencode(StaffPasswordReset::createToken($staff));

        try {
            Mail::to($staff->email)->send(new StaffPasswordResetMail($staff->name, $tenant->name, $resetUrl));
        } catch (Throwable $exception) {
            Log::error('Staff password reset email could not be sent.', ['tenant_admin_id' => $staff->id, 'error' => $exception->getMessage()]);

            return response()->json(['message' => 'We couldn\'t send the reset email right now. Please try again later or contact your organization administrator.'], 503);
        }

        return response()->json(['message' => 'We\'ve sent a reset link to your email.']);
    }

    /**
     * Sets a new password for the staff member a valid reset token belongs to, and signs them out everywhere.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:500'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        $staff = StaffPasswordReset::findStaff($data['token']);
        if (! $staff) {
            throw ValidationException::withMessages(['token' => ['This reset link is invalid or has expired. Please request a new one.']]);
        }

        $staff->forceFill(['password' => Hash::make($data['password'])])->save();
        AdminApiToken::where('tenant_admin_id', $staff->id)->delete();

        return response()->json(['message' => 'Your password has been reset. Sign in with your new password.']);
    }

    public function me(Request $request): JsonResponse
    {
        $admin = $request->attributes->get('tenant_admin');
        $tenant = $request->attributes->get('tenant');

        return response()->json([
            'admin' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email, 'role' => $admin->role],
            'tenant' => $this->tenantPayload($tenant),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $bearer = $request->bearerToken();
        if ($bearer) {
            AdminApiToken::where('token_hash', hash('sha256', $bearer))->delete();
        }

        return response()->json(['message' => 'Signed out.']);
    }

    private function tenantPayload(Tenant $tenant): array
    {
        return ['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug, 'primary_color' => $tenant->primary_color, 'logo_url' => $tenant->logo_url];
    }
}
