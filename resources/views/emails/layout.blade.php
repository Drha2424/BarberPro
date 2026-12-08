<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 0;">
    <tr>
        <td align="center">
            <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:8px;padding:28px;">
                <tr>
                    <td>
                        <p style="margin:0 0 4px;font-size:13px;color:#71717a;">{{ $appName }}</p>
                        <h1 style="margin:0 0 16px;font-size:20px;">@yield('heading')</h1>
                        <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">Halo {{ $customerName }},</p>
                        @yield('intro')

                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border-top:1px solid #e4e4e7;margin-top:16px;">
                            @foreach ([
                                'Kode booking' => $bookingCode,
                                'Layanan' => $serviceName,
                                'Tanggal' => $dateLabel,
                                'Jam' => $timeLabel,
                                'Total' => $total,
                                'Metode bayar' => $paymentMethod,
                                'Status bayar' => $paymentStatus,
                                'Status reservasi' => $status,
                            ] as $label => $value)
                                <tr>
                                    <td style="padding:8px 0;color:#71717a;border-bottom:1px solid #e4e4e7;width:40%;">{{ $label }}</td>
                                    <td style="padding:8px 0;border-bottom:1px solid #e4e4e7;"><strong>{{ $value }}</strong></td>
                                </tr>
                            @endforeach
                        </table>

                        @yield('outro')

                        <p style="margin:24px 0 0;font-size:12px;color:#a1a1aa;">Email ini dikirim otomatis. Waktu ditampilkan dalam WITA.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
