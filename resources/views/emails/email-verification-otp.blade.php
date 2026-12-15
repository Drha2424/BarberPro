<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kode verifikasi email</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 0;">
    <tr>
        <td align="center">
            <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:8px;padding:28px;">
                <tr>
                    <td>
                        <p style="margin:0 0 4px;font-size:13px;color:#71717a;">{{ $appName }}</p>
                        <h1 style="margin:0 0 16px;font-size:20px;">Verifikasi email Anda</h1>
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">Halo {{ $name }},</p>
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">Gunakan kode berikut untuk memverifikasi alamat email Anda:</p>
                        <p style="margin:0 0 16px;font-size:32px;letter-spacing:8px;font-weight:bold;text-align:center;">{{ $code }}</p>
                        <p style="margin:0 0 16px;font-size:14px;line-height:1.5;">Kode ini berlaku {{ $expiresMinutes }} menit. Jangan berikan kode ini kepada siapa pun.</p>
                        <p style="margin:0;font-size:14px;line-height:1.5;">Jika Anda tidak merasa mendaftar atau login di {{ $appName }}, abaikan email ini.</p>
                        <p style="margin:24px 0 0;font-size:12px;color:#a1a1aa;">Email ini dikirim otomatis.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
