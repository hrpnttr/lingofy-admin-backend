<?php

namespace Tests\Feature;

use App\Auth\StaffPasswordReset;
use App\Mail\StaffPasswordResetMail;
use App\Models\AdminApiToken;
use App\Models\TenantAdmin;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class StaffPasswordResetTest extends TenantApiTestCase
{
    private const INCORRECT_DETAILS = 'The organization or email is incorrect.';

    public function test_forgot_password_emails_a_reset_link_to_active_staff(): void
    {
        Mail::fake();
        $staff = $this->staffMember('admin', ['email' => 'teacher@school.test']);

        $this->postJson('/api/admin/forgot-password', ['tenant_slug' => 'LINGOFY', 'email' => 'teacher@school.test'])
            ->assertOk()
            ->assertJson(['message' => 'We\'ve sent a reset link to your email.']);

        Mail::assertSent(StaffPasswordResetMail::class, function (StaffPasswordResetMail $mail) use ($staff) {
            $token = urldecode(substr($mail->resetUrl, strpos($mail->resetUrl, 'token=') + 6));

            return $mail->hasTo('teacher@school.test')
                && str_starts_with($mail->resetUrl, rtrim(config('services.admin_site.url'), '/').'/reset-password?token=')
                && $mail->organizationName === 'Lingofy'
                && StaffPasswordReset::findStaff($token)?->is($staff);
        });
    }

    public function test_forgot_password_rejects_an_unknown_organization_or_email_and_sends_nothing(): void
    {
        Mail::fake();
        $this->staffMember('admin', ['email' => 'teacher@school.test']);
        $this->staffMember('teacher', ['email' => 'former@school.test', 'is_active' => false]);

        $requests = [
            'organization does not exist' => ['tenant_slug' => 'missing', 'email' => 'teacher@school.test'],
            'email not in the organization' => ['tenant_slug' => 'lingofy', 'email' => 'nobody@school.test'],
            'email belongs to another organization' => ['tenant_slug' => 'other', 'email' => 'teacher@school.test'],
            'staff member deactivated' => ['tenant_slug' => 'lingofy', 'email' => 'former@school.test'],
        ];

        foreach ($requests as $case => $request) {
            $this->postJson('/api/admin/forgot-password', $request)
                ->assertUnprocessable()
                ->assertJsonPath('errors.email.0', self::INCORRECT_DETAILS, $case);
        }

        Mail::assertNothingSent();
    }

    public function test_forgot_password_reports_when_the_email_cannot_be_sent(): void
    {
        $this->staffMember('admin', ['email' => 'teacher@school.test']);
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Resend rejected the email.'));

        $this->postJson('/api/admin/forgot-password', ['tenant_slug' => 'lingofy', 'email' => 'teacher@school.test'])
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'We couldn\'t send the reset email right now. Please try again later or contact your organization administrator.');
    }

    public function test_a_valid_link_resets_the_password_once_and_signs_the_staff_member_out(): void
    {
        $staff = $this->staffMember('teacher');
        $this->signedInAs($staff);
        $token = StaffPasswordReset::createToken($staff);

        $this->postJson('/api/admin/reset-password', ['token' => $token, 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertOk();

        $this->assertTrue(Hash::check('brand-new-pass', $staff->fresh()->password));
        $this->assertSame(0, AdminApiToken::where('tenant_admin_id', $staff->id)->count());

        $this->postJson('/api/admin/reset-password', ['token' => $token, 'password' => 'another-pass-1', 'password_confirmation' => 'another-pass-1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');
        $this->assertTrue(Hash::check('brand-new-pass', $staff->fresh()->password));
    }

    public function test_expired_tampered_and_deactivated_links_are_refused(): void
    {
        $staff = $this->staffMember('admin');
        $token = StaffPasswordReset::createToken($staff);
        $payload = ['password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'];

        $this->postJson('/api/admin/reset-password', ['token' => substr($token, 0, -2).'xx', ...$payload])->assertJsonValidationErrors('token');
        $this->postJson('/api/admin/reset-password', ['token' => 'not-a-token', ...$payload])->assertJsonValidationErrors('token');

        $this->travel(StaffPasswordReset::LIFETIME_MINUTES + 1)->minutes();
        $this->postJson('/api/admin/reset-password', ['token' => $token, ...$payload])->assertJsonValidationErrors('token');
        $this->travelBack();

        $staff->forceFill(['is_active' => false])->save();
        $this->postJson('/api/admin/reset-password', ['token' => StaffPasswordReset::createToken($staff), ...$payload])->assertJsonValidationErrors('token');

        $this->assertTrue(Hash::check('password123', TenantAdmin::find($staff->id)->password));
    }

    public function test_the_new_password_must_be_confirmed_and_long_enough(): void
    {
        $token = StaffPasswordReset::createToken($this->staffMember('admin'));

        $this->postJson('/api/admin/reset-password', ['token' => $token, 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertJsonValidationErrors('password');
        $this->postJson('/api/admin/reset-password', ['token' => $token, 'password' => 'brand-new-pass', 'password_confirmation' => 'different-pass'])
            ->assertJsonValidationErrors('password');
    }
}
