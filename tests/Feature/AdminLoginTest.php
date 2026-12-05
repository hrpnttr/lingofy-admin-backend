<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * Test case: staff login, positive and negative cases.
 */
class AdminLoginTest extends TenantApiTestCase
{
    private const WRONG_CREDENTIALS = 'The organization, email, or password is incorrect.';

    // ---- Positive cases ----

    public function test_staff_can_sign_in_with_correct_organization_email_and_password(): void
    {
        $owner = $this->staffMember('owner', ['email' => 'owner@school.test']);

        $response = $this->postJson('/api/admin/login', [
            'tenant_slug' => 'lingofy',
            'email' => 'owner@school.test',
            'password' => 'password123',
        ])->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('admin.id', $owner->id)
            ->assertJsonPath('admin.role', 'owner')
            ->assertJsonPath('tenant.slug', 'lingofy')
            ->assertJsonMissingPath('admin.password');

        $this->assertSame(64, strlen($response->json('access_token')));

        // The returned token works on a protected endpoint.
        $this->getJson('/api/admin/me', ['Authorization' => 'Bearer '.$response->json('access_token')])
            ->assertOk()
            ->assertJsonPath('admin.email', 'owner@school.test');
    }

    public function test_organization_and_email_are_not_case_sensitive(): void
    {
        $this->staffMember('teacher', ['email' => 'teacher@school.test']);

        $this->postJson('/api/admin/login', [
            'tenant_slug' => 'LINGOFY',
            'email' => 'Teacher@School.TEST',
            'password' => 'password123',
        ])->assertOk()->assertJsonPath('admin.role', 'teacher');
    }

    // ---- Negative cases ----

    public function test_wrong_password_is_rejected(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);

        $this->assertRejected(['tenant_slug' => 'lingofy', 'email' => 'owner@school.test', 'password' => 'wrong-password']);
    }

    public function test_password_is_case_sensitive(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);

        $this->assertRejected(['tenant_slug' => 'lingofy', 'email' => 'owner@school.test', 'password' => 'PASSWORD123']);
    }

    public function test_unknown_email_is_rejected(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);

        $this->assertRejected(['tenant_slug' => 'lingofy', 'email' => 'nobody@school.test', 'password' => 'password123']);
    }

    public function test_unknown_organization_is_rejected(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);

        $this->assertRejected(['tenant_slug' => 'no-such-school', 'email' => 'owner@school.test', 'password' => 'password123']);
    }

    public function test_staff_cannot_sign_in_through_another_organization(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);

        $this->assertRejected(['tenant_slug' => 'other', 'email' => 'owner@school.test', 'password' => 'password123']);
    }

    public function test_deactivated_staff_cannot_sign_in(): void
    {
        $this->staffMember('teacher', ['email' => 'teacher@school.test', 'is_active' => false]);

        $this->assertRejected(['tenant_slug' => 'lingofy', 'email' => 'teacher@school.test', 'password' => 'password123']);
    }

    public function test_staff_of_a_deactivated_organization_cannot_sign_in(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);
        DB::table('tenants')->where('id', $this->tenantId)->update(['is_active' => false]);

        $this->assertRejected(['tenant_slug' => 'lingofy', 'email' => 'owner@school.test', 'password' => 'password123']);
    }

    public function test_empty_fields_are_rejected(): void
    {
        $this->postJson('/api/admin/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tenant_slug', 'email', 'password']);
        $this->assertDatabaseCount('admin_api_tokens', 0);
    }

    public function test_invalid_email_format_is_rejected(): void
    {
        $this->postJson('/api/admin/login', ['tenant_slug' => 'lingofy', 'email' => 'not-an-email', 'password' => 'password123'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_sql_injection_attempt_is_rejected(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);

        $this->assertRejected(['tenant_slug' => "lingofy' OR '1'='1", 'email' => 'owner@school.test', 'password' => "' OR '1'='1"]);
    }

    public function test_repeated_attempts_are_rate_limited(): void
    {
        $this->staffMember('owner', ['email' => 'owner@school.test']);
        $attempt = ['tenant_slug' => 'lingofy', 'email' => 'owner@school.test', 'password' => 'wrong-password'];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/admin/login', $attempt)->assertUnprocessable();
        }

        // Even the correct password is blocked once the limit is hit.
        $this->postJson('/api/admin/login', [...$attempt, 'password' => 'password123'])->assertTooManyRequests();
    }

    public function test_an_invalid_token_cannot_reach_protected_endpoints(): void
    {
        $this->getJson('/api/admin/me')->assertUnauthorized();
        $this->getJson('/api/admin/me', ['Authorization' => 'Bearer '.str_repeat('a', 64)])->assertUnauthorized();
    }

    /**
     * Every failed sign-in gets the same message and issues no token.
     */
    private function assertRejected(array $credentials): void
    {
        $this->postJson('/api/admin/login', $credentials)
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', self::WRONG_CREDENTIALS)
            ->assertJsonMissingPath('access_token');

        $this->assertDatabaseCount('admin_api_tokens', 0);
    }
}
