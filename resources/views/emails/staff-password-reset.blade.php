<div style="font-family: Arial, sans-serif; color: #1F2937; max-width: 480px;">
  <h2 style="color: #2563EB;">Reset your Lingofy Admin password</h2>
  <p>Hi {{ $staffName }},</p>
  <p>We received a request to reset your password for <strong>{{ $organizationName }}</strong> on Lingofy Admin. Click the button below to choose a new one. This link expires in {{ $minutes }} minutes and can be used once.</p>
  <p><a href="{{ $resetUrl }}" style="display: inline-block; background: #2563EB; color: #ffffff; padding: 12px 20px; border-radius: 8px; text-decoration: none; font-weight: bold;">Reset password</a></p>
  <p style="font-size: 13px; color: #6B7280;">If the button doesn't work, copy this link into your browser:<br>{{ $resetUrl }}</p>
  <p style="font-size: 13px; color: #6B7280;">Resetting your password signs you out on every device. If you didn't ask to reset it, you can ignore this email. Your password won't change.</p>
</div>
