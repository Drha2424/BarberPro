<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Email kode OTP verifikasi email (bahasa Indonesia).
 * Sengaja TIDAK antre: dikirim langsung setelah commit supaya kegagalan SMTP
 * bisa ditangkap dan dilaporkan sebagai otp_sent=false pada respons yang sama.
 * Kode hanya ada di memori email ini, tidak pernah disimpan dalam bentuk asli.
 */
class EmailVerificationOtpMail extends Mailable
{
    public function __construct(
        public string $name,
        public string $code,
        public int $expiresMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Kode verifikasi email '.config('app.name'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.email-verification-otp', with: [
            'appName' => config('app.name'),
        ]);
    }
}
