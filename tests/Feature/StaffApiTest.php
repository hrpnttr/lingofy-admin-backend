<?php

namespace Tests\Feature;

use App\Models\AdminApiToken;
use Illuminate\Support\Facades\Hash;

class StaffApiTest extends TenantApiTestCase
{
    public function test_admin_can_add_a_teacher_who_can_then_sign_in(): void
    {
        $owner = $this->staffMember('owner');

        $this->postJson('/api/admin/staff', [
            'name' => 'Maria Teacher',
            'email' => 'Maria@School.test',
            'role' => 'teacher',
            'password' => 'secret-pass',
        ], $this->signedInAs($owner))
            ->assertCreated()
            ->assertJsonPath('email', 'maria@school.test')
            ->assertJsonPath('role', 'teacher')
            ->assertJsonPath('is_active', true);

        $this->postJson('/api/admin/login', [
            'tenant_slug' => 'lingofy',
            'email' => 'maria@school.test',
            'password' => 'secret-pass',
        ])->assertOk()->assertJsonPath('admin.role', 'teacher');
    }

    public function test_staff_email_must_be_unique_within_the_organization(): void
    {
        $owner = $this->staffMember('owner');
        $this->staffMember('teacher', ['email' => 'taken@school.test']);

        $this->postJson('/api/admin/staff', [
            'name' => 'Someone',
            'email' => 'taken@school.test',
            'role' => 'teacher',
            'password' => 'secret-pass',
        ], $this->signedInAs($owner))->assertJsonValidationErrors(['email']);
    }

    public function test_owner_role_cannot_be_assigned(): void
    {
        $owner = $this->staffMember('owner');

        $this->postJson('/api/admin/staff', [
            'name' => 'Second Owner',
            'email' => 'owner2@school.test',
            'role' => 'owner',
            'password' => 'secret-pass',
        ], $this->signedInAs($owner))->assertJsonValidationErrors(['role']);
    }

    public function test_deactivating_staff_signs_them_out(): void
    {
        $owner = $this->staffMember('owner');
        $teacher = $this->staffMember('teacher');
        $teacherHeaders = $this->signedInAs($teacher);

        $this->patchJson("/api/admin/staff/{$teacher->id}", ['is_active' => false], $this->signedInAs($owner))
            ->assertOk()
            ->assertJsonPath('is_active', false);

        $this->assertSame(0, AdminApiToken::where('tenant_admin_id', $teacher->id)->count());
        $this->getJson('/api/admin/class-sessions', $teacherHeaders)->assertUnauthorized();
    }

    public function test_password_reset_replaces_the_password(): void
    {
        $owner = $this->staffMember('owner');
        $teacher = $this->staffMember('teacher');

        $this->patchJson("/api/admin/staff/{$teacher->id}", ['password' => 'brand-new-pass'], $this->signedInAs($owner))->assertOk();

        $this->assertTrue(Hash::check('brand-new-pass', $teacher->fresh()->password));
    }

    public function test_owner_cannot_be_deactivated_and_admins_cannot_deactivate_themselves(): void
    {
        $owner = $this->staffMember('owner');
        $admin = $this->staffMember('admin');

        $this->patchJson("/api/admin/staff/{$owner->id}", ['is_active' => false], $this->signedInAs($admin))->assertUnprocessable();
        $this->patchJson("/api/admin/staff/{$admin->id}", ['is_active' => false], $this->signedInAs($admin))->assertUnprocessable();
        $this->patchJson("/api/admin/staff/{$admin->id}", ['name' => 'Renamed Admin'], $this->signedInAs($admin))->assertOk();
    }

    public function test_staff_from_another_organization_cannot_be_edited(): void
    {
        $owner = $this->staffMember('owner');
        $outsider = $this->staffMember('teacher', ['tenant_id' => $this->otherTenantId]);

        $this->patchJson("/api/admin/staff/{$outsider->id}", ['name' => 'Hijacked'], $this->signedInAs($owner))->assertNotFound();
        $this->getJson('/api/admin/staff', $this->signedInAs($owner))->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_teachers_cannot_manage_staff_or_reach_admin_areas(): void
    {
        $teacher = $this->staffMember('teacher');
        $headers = $this->signedInAs($teacher);

        $this->getJson('/api/admin/staff', $headers)->assertForbidden();
        $this->getJson('/api/admin/students', $headers)->assertForbidden();
        $this->getJson('/api/admin/me', $headers)->assertOk()->assertJsonPath('admin.role', 'teacher');
    }
}
