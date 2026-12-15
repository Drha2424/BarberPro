<?php

return [
    // Masa berlaku satu kode OTP (menit).
    'expires_minutes' => (int) env('OTP_EXPIRES_MINUTES', 10),

    // Jumlah kode salah sebelum kode dibatalkan dan user harus minta kode baru.
    'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),

    // Jeda minimal antar pengiriman kode ke email yang sama (detik).
    'resend_cooldown_seconds' => (int) env('OTP_RESEND_COOLDOWN_SECONDS', 60),
];
