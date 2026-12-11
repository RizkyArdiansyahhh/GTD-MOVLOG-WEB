<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Akun Customer GTD-MoveLog Telah Dibuat</title>
</head>
<body style="margin:0; padding:0; background-color:#F5F7FC; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color:#1E293B; -webkit-font-smoothing:antialiased;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#F5F7FC; padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:600px; background-color:#FFFFFF; border-radius:14px; overflow:hidden; border:1px solid #E2E8F0; box-shadow:0 4px 20px rgba(6, 40, 58, 0.06);">
                    <!-- Brand Header -->
                    <tr>
                        <td style="background-color:#06283A; padding:28px 32px; border-bottom:4px solid #F6C343;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td>
                                        <span style="display:inline-block; background-color:#F6C343; color:#06283A; font-weight:800; font-size:12px; letter-spacing:0.06em; padding:4px 10px; border-radius:6px; text-transform:uppercase;">
                                            GTD-MoveLog
                                        </span>
                                        <h1 style="margin:14px 0 4px 0; font-size:20px; line-height:1.3; font-weight:700; color:#FFFFFF;">
                                            Akun Portal Customer Berhasil Dibuat
                                        </h1>
                                        <p style="margin:0; font-size:13px; line-height:1.5; color:#CBD5E1;">
                                            Global Trans Djaya &mdash; Logistics Management System
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Body Content -->
                    <tr>
                        <td style="padding:32px;">
                            <p style="margin:0 0 16px 0; font-size:15px; line-height:1.6; color:#0F172A;">
                                Halo Tim <strong>{{ $companyName }}</strong>,
                            </p>

                            <p style="margin:0 0 20px 0; font-size:14px; line-height:1.65; color:#334155;">
                                Super Admin <strong>GTD-MoveLog</strong> telah berhasil membuat akun Customer baru yang terhubung dengan perusahaan Anda. Berikut adalah ringkasan informasi akun yang baru dibuat:
                            </p>

                            <!-- Account Info Box -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; margin-bottom:24px;">
                                <tr>
                                    <td style="padding:18px 20px;">
                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="font-size:13.5px; line-height:1.6;">
                                            <tr>
                                                <td style="padding:5px 0; color:#64748B; width:170px; vertical-align:top;">Nama PT / Company</td>
                                                <td style="padding:5px 0; color:#06283A; font-weight:700;">{{ $companyName }}</td>
                                            </tr>
                                            <tr>
                                                <td style="padding:5px 0; color:#64748B; vertical-align:top;">Nama Lengkap Pengguna</td>
                                                <td style="padding:5px 0; color:#0F172A; font-weight:600;">{{ $name }}</td>
                                            </tr>
                                            <tr>
                                                <td style="padding:5px 0; color:#64748B; vertical-align:top;">Email / Username Akun</td>
                                                <td style="padding:5px 0; color:#0F172A; font-weight:600;">{{ $email }}</td>
                                            </tr>
                                            <tr>
                                                <td style="padding:5px 0; color:#64748B; vertical-align:top;">Status Akun</td>
                                                <td style="padding:5px 0;">
                                                    <span style="display:inline-block; background-color:#DCFCE7; color:#166534; font-size:12px; font-weight:700; padding:2px 10px; border-radius:999px;">
                                                        {{ $statusLabel }}
                                                    </span>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <!-- Activation & Password Setup Instructions -->
                            <div style="background-color:#FFFBEB; border:1px solid #FDE68A; border-left:4px solid #F6C343; border-radius:8px; padding:16px 18px; margin-bottom:24px;">
                                <p style="margin:0 0 8px 0; font-size:14px; font-weight:700; color:#06283A;">
                                    Instruksi Aktivasi Akun &amp; Pembuatan Password Awal
                                </p>
                                <ol style="margin:0; padding-left:18px; font-size:13.5px; line-height:1.65; color:#475569;">
                                    <li style="margin-bottom:6px;">
                                        Demi keamanan, sistem tidak mengirimkan kata sandi melalui email. Klik tombol <strong>Aktivasi Akun &amp; Buat Password</strong> di bawah untuk menetapkan password awal akun Anda secara aman.
                                    </li>
                                    <li style="margin-bottom:6px;">
                                        Tautan pembuatan password awal ini berlaku selama <strong>{{ $expiryMinutes }} menit</strong> dan hanya dapat digunakan satu kali.
                                    </li>
                                    <li style="margin-bottom:0;">
                                        Setelah password berhasil disimpan, Anda dapat masuk ke portal <strong>GTD-MoveLog</strong> menggunakan email akun <strong>{{ $email }}</strong>. Jika tautan telah kedaluwarsa, gunakan menu <em>Lupa Password</em> pada halaman login untuk meminta tautan baru.
                                    </li>
                                </ol>
                            </div>

                            <!-- Primary & Secondary Action Buttons -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-bottom:24px;">
                                <tr>
                                    <td align="center" style="padding-bottom:12px;">
                                        <a href="{{ $activationUrl }}" target="_blank" rel="noopener noreferrer" style="display:inline-block; background-color:#F6C343; color:#06283A; font-size:14px; font-weight:700; text-decoration:none; padding:13px 26px; border-radius:10px;">
                                            Aktivasi Akun &amp; Buat Password
                                        </a>
                                    </td>
                                </tr>
                                <tr>
                                    <td align="center">
                                        <a href="{{ $loginUrl }}" target="_blank" rel="noopener noreferrer" style="display:inline-block; background-color:#06283A; color:#FFFFFF; font-size:13px; font-weight:600; text-decoration:none; padding:10px 22px; border-radius:8px;">
                                            Akses Portal GTD-MoveLog
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <!-- Fallback URLs -->
                            <div style="border-top:1px solid #E2E8F0; padding-top:18px; font-size:12px; line-height:1.6; color:#64748B;">
                                <p style="margin:0 0 8px 0;">
                                    Jika tombol di atas tidak berfungsi, salin dan tempel tautan berikut pada browser Anda:
                                </p>
                                <p style="margin:0 0 6px 0; word-break:break-all;">
                                    <strong>Aktivasi / Buat Password:</strong><br>
                                    <a href="{{ $activationUrl }}" style="color:#0369A1; text-decoration:underline;">{{ $activationUrl }}</a>
                                </p>
                                <p style="margin:0; word-break:break-all;">
                                    <strong>Login GTD-MoveLog:</strong><br>
                                    <a href="{{ $loginUrl }}" style="color:#0369A1; text-decoration:underline;">{{ $loginUrl }}</a>
                                </p>
                            </div>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background-color:#F8FAFC; padding:20px 32px; border-top:1px solid #E2E8F0; text-align:center;">
                            <p style="margin:0 0 4px 0; font-size:12px; font-weight:600; color:#334155;">
                                Tim GTD-MoveLog &ndash; Global Trans Djaya
                            </p>
                            <p style="margin:0; font-size:11px; color:#94A3B8;">
                                Email ini dikirim otomatis ke alamat email perusahaan terdaftar. Mohon tidak membalas email ini.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
