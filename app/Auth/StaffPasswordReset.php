<?php

namespace App\Auth;

use App\Models\Tenant;
use App\Models\TenantAdmin;

/**
 * Signed, expiring password reset tokens for staff (tenant admins).
 *
 * The signature covers the staff member's current password hash, so a token stops working as soon as
 * the password changes: each link resets the password once, and older links die with it. No database
 * table is needed.
 */
class StaffPasswordReset
{
    public const LIFETIME_MINUTES = 60;

    public static function createToken(TenantAdmin $staff): string
    {
        $expires = now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp();

        return self::base64UrlEncode($staff->id.'.'.$expires).'.'.self::sign($staff, $expires);
    }

    /**
     * The active staff member the token belongs to, or null when it is malformed, expired,
     * tampered with, already used, or the account or organization has been deactivated.
     */
    public static function findStaff(string $token): ?TenantAdmin
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }

        $payload = self::base64UrlDecode($parts[0]);
        if ($payload === null || ! preg_match('/^(\d+)\.(\d+)$/', $payload, $matches)) {
            return null;
        }

        [$staffId, $expires] = [(int) $matches[1], (int) $matches[2]];
        if ($expires < now()->getTimestamp()) {
            return null;
        }

        $staff = TenantAdmin::where('id', $staffId)->where('is_active', true)->first();
        if (! $staff || ! Tenant::where('id', $staff->tenant_id)->where('is_active', true)->exists()) {
            return null;
        }

        return hash_equals(self::sign($staff, $expires), $parts[1]) ? $staff : null;
    }

    private static function sign(TenantAdmin $staff, int $expires): string
    {
        $data = implode('|', [$staff->id, $staff->tenant_id, $staff->email, $expires, (string) $staff->password]);

        return self::base64UrlEncode(hash_hmac('sha256', $data, 'staff-password-reset|'.config('app.key'), true));
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
