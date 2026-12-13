@php
    $logoPath = public_path('logo.png');
    $logoSrc = isset($message) && file_exists($logoPath)
        ? $message->embed($logoPath)
        : rtrim((string) config('app.url', 'http://localhost'), '/') . '/logo.png';

    $displayStatus = match ($statusLabel) {
        'Aktif' => 'Active',
        'Tidak Aktif' => 'Inactive',
        default => $statusLabel,
    };

    if ($expiryMinutes > 60 && $expiryMinutes % 60 === 0) {
        $hours = (int) ($expiryMinutes / 60);
        $expiryText = $hours . ' ' . ($hours === 1 ? 'hour' : 'hours');
    } else {
        $expiryText = $expiryMinutes . ' ' . ($expiryMinutes === 1 ? 'minute' : 'minutes');
    }
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>Your GTD-MoveLog Account Has Been Created</title>
    <style type="text/css">
        @media only screen and (max-width: 620px) {
            .email-wrapper {
                padding: 24px 12px !important;
            }
            .email-card-body {
                padding: 28px 24px !important;
            }
            .detail-label {
                width: 120px !important;
            }
        }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#F4F6FA; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color:#334155; -webkit-font-smoothing:antialiased; -webkit-text-size-adjust:100%; -ms-text-size-adjust:100%;">
    <!-- Preheader -->
    <div style="display:none; font-size:1px; line-height:1px; max-height:0; max-width:0; opacity:0; overflow:hidden; mso-hide:all;">
        Your GTD-MoveLog account is ready for activation. Set your password to get started.
    </div>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="email-wrapper" style="background-color:#F4F6FA; padding:40px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:580px; margin:0 auto;">
                    <!-- Brand Logo Header (Minimalist, above card) -->
                    <tr>
                        <td align="left" style="padding:0 0 20px 0;">
                            <img src="{{ $logoSrc }}" alt="GTD-MoveLog" width="52" height="38" style="display:block; width:52px; height:38px; border:0; outline:none; text-decoration:none; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:18px; font-weight:700; color:#06283A;">
                        </td>
                    </tr>

                    <!-- Main Clean White Email Container -->
                    <tr>
                        <td style="background-color:#FFFFFF; border:1px solid #E5E7EB; border-top:3px solid #F6C343; border-radius:4px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td class="email-card-body" style="padding:40px 40px 36px 40px; text-align:left;">
                                        <!-- Greeting & Account Creation Notification -->
                                        <p style="margin:0 0 20px 0; font-size:15px; line-height:1.65; color:#06283A; font-weight:600;">
                                            Dear {{ $companyName }} Team,
                                        </p>

                                        <p style="margin:0 0 16px 0; font-size:15px; line-height:1.65; color:#334155;">
                                            The administrator of <strong style="color:#06283A; font-weight:600;">{{ $companyName }}</strong> has created a new user account for your company on GTD-MoveLog.
                                        </p>

                                        <!-- Readiness & Activation Instructions -->
                                        <p style="margin:0 0 16px 0; font-size:15px; line-height:1.65; color:#334155;">
                                            Your account is now ready for activation.
                                        </p>

                                        <p style="margin:0 0 28px 0; font-size:15px; line-height:1.65; color:#334155;">
                                            @if(!empty($email))
                                                To get started, please set your password using the button below. Once completed, you can sign in to GTD-MoveLog using your registered email address.
                                            @else
                                                To get started, please enter your email address and set your password using the button below. Once completed, you can sign in to GTD-MoveLog using your registered email address.
                                            @endif
                                        </p>

                                        <!-- Account Details (Simple Text Rows) -->
                                        <p style="margin:0 0 10px 0; font-size:13px; line-height:1.4; font-weight:700; letter-spacing:0.04em; text-transform:uppercase; color:#06283A;">
                                            Account Details
                                        </p>

                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-top:1px solid #E5E7EB; border-bottom:1px solid #E5E7EB; margin-bottom:28px;">
                                            <tr>
                                                <td class="detail-label" style="padding:10px 12px 6px 0; font-size:14px; line-height:1.5; color:#64748B; width:145px; vertical-align:top;">
                                                    Company
                                                </td>
                                                <td style="padding:10px 0 6px 0; font-size:14px; line-height:1.5; color:#0F172A; font-weight:600; vertical-align:top;">
                                                    {{ $companyName }}
                                                </td>
                                            </tr>
                                            <tr>
                                                <td class="detail-label" style="padding:6px 12px 6px 0; font-size:14px; line-height:1.5; color:#64748B; width:145px; vertical-align:top;">
                                                    User Name
                                                </td>
                                                <td style="padding:6px 0; font-size:14px; line-height:1.5; color:#0F172A; font-weight:500; vertical-align:top;">
                                                    {{ $name }}
                                                </td>
                                            </tr>
                                            <tr>
                                                <td class="detail-label" style="padding:6px 12px 6px 0; font-size:14px; line-height:1.5; color:#64748B; width:145px; vertical-align:top;">
                                                    Email Address
                                                </td>
                                                <td style="padding:6px 0; font-size:14px; line-height:1.5; color:#0F172A; font-weight:500; vertical-align:top;">
                                                    @if(!empty($email))
                                                        {{ $email }}
                                                    @else
                                                        <span style="color:#64748B; font-style:italic;">Not set yet (will be entered during activation)</span>
                                                    @endif
                                                </td>
                                            </tr>
                                            <tr>
                                                <td class="detail-label" style="padding:6px 12px 10px 0; font-size:14px; line-height:1.5; color:#64748B; width:145px; vertical-align:top;">
                                                    Account Status
                                                </td>
                                                <td style="padding:6px 0 10px 0; font-size:14px; line-height:1.5; color:#06283A; font-weight:600; vertical-align:top;">
                                                    {{ $displayStatus }}
                                                </td>
                                            </tr>
                                        </table>

                                        <!-- Primary Action Button -->
                                        <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 24px 0;">
                                            <tr>
                                                <td align="left" bgcolor="#06283A" style="border-radius:6px;">
                                                    <a href="{{ $activationUrl }}" target="_blank" rel="noopener noreferrer" style="display:inline-block; padding:13px 26px; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:14px; font-weight:600; line-height:1.2; color:#FFFFFF; text-decoration:none; border-radius:6px; background-color:#06283A; border:1px solid #06283A;">
                                                        Activate Account &amp; Set Password
                                                    </a>
                                                </td>
                                            </tr>
                                        </table>

                                        <!-- Expiration Notice -->
                                        <p style="margin:0 0 20px 0; font-size:13.5px; line-height:1.65; color:#64748B;">
                                            Please note that this link is valid for {{ $expiryText }} and can only be used once. If the link expires, you can request a new one using the Forgot Password option on the <a href="{{ $loginUrl }}" target="_blank" rel="noopener noreferrer" style="color:#06283A; text-decoration:underline;">login page</a>.
                                        </p>

                                        <!-- Closing Message & Company Identification -->
                                        <p style="margin:0 0 24px 0; font-size:14px; line-height:1.65; color:#334155;">
                                            If you need assistance, please contact the GTD-MoveLog administrator.
                                        </p>

                                        <p style="margin:0 0 6px 0; font-size:14px; line-height:1.6; color:#334155;">
                                            Best regards,
                                        </p>

                                        <p style="margin:0; font-size:14px; line-height:1.6; color:#334155;">
                                            <strong style="color:#06283A; font-weight:600;">GTD-MoveLog Team</strong><br>
                                            Global Trans Djaya<br>
                                            <span style="color:#64748B; font-size:13px;">Logistics Management System</span>
                                        </p>

                                        <!-- Subtle Fallback Link -->
                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:28px; border-top:1px solid #F1F5F9;">
                                            <tr>
                                                <td style="padding-top:16px; font-size:12px; line-height:1.6; color:#94A3B8;">
                                                    If the button above does not work, copy and paste this link into your browser:<br>
                                                    <a href="{{ $activationUrl }}" target="_blank" rel="noopener noreferrer" style="color:#475569; text-decoration:underline; word-break:break-all;">{{ $activationUrl }}</a>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
