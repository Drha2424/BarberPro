<?php

namespace App\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Info(
    title: 'BarberPro API',
    version: '1.0.0',
    description: 'Dokumentasi REST API BarberPro. Endpoint admin membutuhkan token Sanctum dan role admin.'
)]
#[OA\Server(url: 'http://127.0.0.1:8000', description: 'Server lokal Laravel')]
#[OA\SecurityScheme(
    securityScheme: 'bearerAuth',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum token',
    description: 'Login (akun terverifikasi) atau verifikasi OTP untuk memperoleh token, lalu gunakan token pada tombol Authorize.'
)]
class OpenApiSpec
{
    // Skema respons umum sengaja dibuat generik karena bentuk kolom model mengikuti database aplikasi.

    #[OA\Post(
        path: '/api/register',
        operationId: 'register',
        summary: 'Registrasi pelanggan',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'email', 'phone', 'password'],
            properties: [
                new OA\Property(property: 'name', type: 'string', maxLength: 255, example: 'Budi'),
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'budi@example.com'),
                new OA\Property(property: 'phone', type: 'string', pattern: '^\\+?[0-9]{8,15}$', example: '+628123456789'),
                new OA\Property(property: 'password', type: 'string', minLength: 8, example: 'Rahasia123')
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'Registrasi berhasil dan kode OTP dikirim ke email. Tidak ada token: token diberikan setelah OTP diverifikasi di /api/email/verify-otp. otp_sent=false berarti email gagal dikirim; gunakan kirim ulang.'),
            new OA\Response(response: 429, description: 'Terlalu banyak request (throttle 5 per menit).'),
            new OA\Response(response: 422, description: 'Validasi gagal, misalnya email sudah digunakan atau nomor telepon tidak valid.')
        ]
    )]
    public function register(): void {}

    #[OA\Post(
        path: '/api/login',
        operationId: 'login',
        summary: 'Login',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email', 'password'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'budi@example.com'),
                new OA\Property(property: 'password', type: 'string', example: 'Rahasia123')
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Login berhasil; respons berisi token dan data user.'),
            new OA\Response(response: 401, description: 'Email atau password salah.'),
            new OA\Response(response: 403, description: 'Password benar tetapi email belum diverifikasi: code EMAIL_NOT_VERIFIED, tanpa token. OTP baru dikirim kecuali masih dalam cooldown 60 detik (otp_cooldown=true). Berlaku juga untuk akun lama dan admin.'),
            new OA\Response(response: 422, description: 'Validasi input gagal.'),
            new OA\Response(response: 429, description: 'Terlalu banyak request (throttle 5 per menit).')
        ]
    )]
    public function login(): void {}

    #[OA\Post(
        path: '/api/logout',
        operationId: 'logout',
        summary: 'Logout dan hapus token yang sedang digunakan',
        tags: ['Authentication'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Logout berhasil.'),
            new OA\Response(response: 401, description: 'Token tidak ada atau tidak valid.')
        ]
    )]
    public function logout(): void {}

    #[OA\Get(
        path: '/api/me',
        operationId: 'me',
        summary: 'Informasi user yang sedang login',
        tags: ['Authentication'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Berhasil mengambil data user.'),
            new OA\Response(response: 401, description: 'Token tidak ada atau tidak valid.')
        ]
    )]
    public function me(): void {}

    #[OA\Post(
        path: '/api/forgot-password',
        operationId: 'forgotPassword',
        summary: 'Meminta link reset password',
        tags: ['Password Reset'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email'],
            properties: [new OA\Property(property: 'email', type: 'string', format: 'email', example: 'budi@example.com')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Pesan respons dibuat sama untuk membantu mencegah penebakan email terdaftar.'),
            new OA\Response(response: 422, description: 'Validasi email gagal.')
        ]
    )]
    public function forgotPassword(): void {}

    #[OA\Post(
        path: '/api/email/verify-otp',
        operationId: 'verifyEmailOtp',
        summary: 'Verifikasi email dengan kode OTP 6 digit',
        description: 'Kode berlaku 10 menit dan maksimal 5 kali salah. Berhasil: email_verified_at diisi dan token Sanctum dikembalikan.',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email', 'otp'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'budi@example.com'),
                new OA\Property(property: 'otp', type: 'string', pattern: '^[0-9]{6}$', example: '042317')
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Email terverifikasi; respons berisi token dan data user.'),
            new OA\Response(response: 422, description: 'Validasi gagal, atau code OTP_INVALID, OTP_EXPIRED, OTP_ATTEMPTS_EXCEEDED.'),
            new OA\Response(response: 429, description: 'Terlalu banyak request (throttle 10 per menit per IP).')
        ]
    )]
    public function verifyEmailOtp(): void {}

    #[OA\Post(
        path: '/api/email/resend-otp',
        operationId: 'resendEmailOtp',
        summary: 'Kirim ulang kode OTP verifikasi email',
        description: 'Respons selalu sama untuk email terdaftar, tidak terdaftar, maupun sudah terverifikasi. Kode baru membatalkan kode lama. Jeda kirim ulang 60 detik.',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email'],
            properties: [new OA\Property(property: 'email', type: 'string', format: 'email', example: 'budi@example.com')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Permintaan diterima (pesan sama apa pun status email).'),
            new OA\Response(response: 422, description: 'Validasi email gagal.'),
            new OA\Response(response: 429, description: 'Masih dalam cooldown: code OTP_RESEND_COOLDOWN dan retry_after (detik); atau throttle 5 per menit per IP.')
        ]
    )]
    public function resendEmailOtp(): void {}

    #[OA\Post(
        path: '/api/reset-password',
        operationId: 'resetPassword',
        summary: 'Mengubah password dengan token reset email',
        tags: ['Password Reset'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['token', 'email', 'password'],
            properties: [
                new OA\Property(property: 'token', type: 'string', example: 'token-dari-email'),
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'budi@example.com'),
                new OA\Property(property: 'password', type: 'string', minLength: 8, example: 'PasswordBaru123')
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Password berhasil diubah dan token login lama dihapus.'),
            new OA\Response(response: 422, description: 'Validasi gagal atau token reset tidak valid/kedaluwarsa.')
        ]
    )]
    public function resetPassword(): void {}

    #[OA\Get(
        path: '/api/services',
        operationId: 'listServices',
        summary: 'Daftar layanan aktif',
        tags: ['Services'],
        responses: [new OA\Response(response: 200, description: 'Daftar layanan aktif berhasil diambil.')]
    )]
    public function listServices(): void {}

    #[OA\Get(
        path: '/api/services/{id}',
        operationId: 'showService',
        summary: 'Detail layanan aktif',
        tags: ['Services'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID layanan', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Detail layanan berhasil diambil.'),
            new OA\Response(response: 404, description: 'Layanan tidak ditemukan atau tidak aktif.'),
            new OA\Response(response: 422, description: 'Format UUID tidak valid.')
        ]
    )]
    public function showService(): void {}

    #[OA\Get(
        path: '/api/slots',
        operationId: 'listAvailableSlots',
        summary: 'Daftar slot dan sisa kapasitas untuk tanggal tertentu',
        tags: ['Slots'],
        parameters: [new OA\Parameter(name: 'date', in: 'query', required: true, description: 'Tanggal reservasi; hari ini atau setelahnya', schema: new OA\Schema(type: 'string', format: 'date', example: '2026-11-01'))],
        responses: [
            new OA\Response(response: 200, description: 'Daftar slot berisi time, remaining, dan available.'),
            new OA\Response(response: 422, description: 'Tanggal wajib, format harus YYYY-MM-DD, dan tidak boleh sebelum hari ini.')
        ]
    )]
    public function listAvailableSlots(): void {}

    #[OA\Post(
        path: '/api/reservations',
        operationId: 'createReservation',
        summary: 'Membuat reservasi pelanggan',
        tags: ['Customer Reservations'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['service_id', 'booking_date', 'booking_time', 'payment_method'],
            properties: [
                new OA\Property(property: 'service_id', type: 'string', format: 'uuid', example: '11111111-1111-4111-8111-111111111111'),
                new OA\Property(property: 'booking_date', type: 'string', format: 'date', example: '2026-11-01'),
                new OA\Property(property: 'booking_time', type: 'string', pattern: '^([01]\\d|2[0-3]):[0-5]\\d$', example: '10:30'),
                new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 255, example: 'Potong pendek'),
                new OA\Property(property: 'payment_method', type: 'string', enum: ['CASH', 'QRIS'], example: 'CASH')
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'Reservasi dibuat; harga dan identitas pelanggan diambil dari data server.'),
            new OA\Response(response: 401, description: 'Token tidak ada atau tidak valid.'),
            new OA\Response(response: 422, description: 'Input tidak valid, akun belum memiliki nomor telepon, layanan tidak aktif, atau slot tidak tersedia/penuh.')
        ]
    )]
    public function createReservation(): void {}

    #[OA\Get(
        path: '/api/my-reservations',
        operationId: 'listMyReservations',
        summary: 'Daftar reservasi pelanggan yang sedang login',
        tags: ['Customer Reservations'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, example: 1))
        ],
        responses: [
            new OA\Response(response: 200, description: 'Daftar reservasi dengan pagination (20 data per halaman).'),
            new OA\Response(response: 401, description: 'Token tidak ada atau tidak valid.')
        ]
    )]
    public function listMyReservations(): void {}

    #[OA\Get(
        path: '/api/my-reservations/{id}',
        operationId: 'showMyReservation',
        summary: 'Detail reservasi milik pelanggan yang sedang login',
        tags: ['Customer Reservations'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID reservasi', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Detail reservasi berhasil diambil.'),
            new OA\Response(response: 401, description: 'Token tidak ada atau tidak valid.'),
            new OA\Response(response: 404, description: 'Reservasi tidak ditemukan atau bukan milik user ini.')
        ]
    )]
    public function showMyReservation(): void {}

    #[OA\Get(
        path: '/api/admin/services',
        operationId: 'adminListServices',
        summary: 'Daftar semua layanan, termasuk nonaktif',
        tags: ['Admin - Services'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Daftar semua layanan.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.')
        ]
    )]
    public function adminListServices(): void {}

    #[OA\Post(
        path: '/api/admin/services',
        operationId: 'adminCreateService',
        summary: 'Membuat layanan',
        tags: ['Admin - Services'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'price', 'duration_minutes'],
            properties: [
                new OA\Property(property: 'name', type: 'string', maxLength: 255, example: 'Haircut'),
                new OA\Property(property: 'description', type: 'string', nullable: true, maxLength: 500, example: 'Potong rambut reguler'),
                new OA\Property(property: 'price', type: 'number', minimum: 0, maximum: 9999999999, example: 50000),
                new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 5, maximum: 600, example: 30),
                new OA\Property(property: 'icon', type: 'string', nullable: true, maxLength: 50, pattern: '^[a-z0-9_]+$', example: 'scissors'),
                new OA\Property(property: 'badge', type: 'string', nullable: true, maxLength: 50, example: 'Popular'),
                new OA\Property(property: 'is_active', type: 'boolean', example: true)
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'Layanan berhasil dibuat.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 422, description: 'Validasi input gagal.')
        ]
    )]
    public function adminCreateService(): void {}

    #[OA\Put(
        path: '/api/admin/services/{id}',
        operationId: 'adminUpdateService',
        summary: 'Memperbarui layanan',
        tags: ['Admin - Services'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID layanan', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'name', type: 'string', maxLength: 255, example: 'Haircut Premium'),
                new OA\Property(property: 'description', type: 'string', nullable: true, maxLength: 500),
                new OA\Property(property: 'price', type: 'number', minimum: 0, maximum: 9999999999, example: 75000),
                new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 5, maximum: 600, example: 45),
                new OA\Property(property: 'icon', type: 'string', nullable: true, maxLength: 50, pattern: '^[a-z0-9_]+$'),
                new OA\Property(property: 'badge', type: 'string', nullable: true, maxLength: 50),
                new OA\Property(property: 'is_active', type: 'boolean', example: true)
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Layanan berhasil diperbarui.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 404, description: 'Layanan tidak ditemukan.'),
            new OA\Response(response: 422, description: 'Validasi input gagal atau UUID tidak valid.')
        ]
    )]
    public function adminUpdateService(): void {}

    #[OA\Delete(
        path: '/api/admin/services/{id}',
        operationId: 'adminDeleteService',
        summary: 'Menghapus layanan yang belum memiliki riwayat reservasi',
        tags: ['Admin - Services'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID layanan', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Layanan berhasil dihapus.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 404, description: 'Layanan tidak ditemukan.'),
            new OA\Response(response: 409, description: 'Layanan sudah memiliki riwayat reservasi; nonaktifkan layanan sebagai gantinya.')
        ]
    )]
    public function adminDeleteService(): void {}

    #[OA\Get(
        path: '/api/admin/slots',
        operationId: 'adminListSlots',
        summary: 'Daftar semua slot waktu',
        tags: ['Admin - Slots'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Daftar slot waktu.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.')
        ]
    )]
    public function adminListSlots(): void {}

    #[OA\Post(
        path: '/api/admin/slots',
        operationId: 'adminCreateSlot',
        summary: 'Membuat slot waktu',
        tags: ['Admin - Slots'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['slot_time', 'capacity'],
            properties: [
                new OA\Property(property: 'slot_time', type: 'string', pattern: '^([01]\\d|2[0-3]):[0-5]\\d$', example: '10:30'),
                new OA\Property(property: 'capacity', type: 'integer', minimum: 0, maximum: 50, example: 3),
                new OA\Property(property: 'is_active', type: 'boolean', example: true)
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'Slot berhasil dibuat.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 422, description: 'Validasi gagal atau slot dengan jam tersebut sudah ada.')
        ]
    )]
    public function adminCreateSlot(): void {}

    #[OA\Put(
        path: '/api/admin/slots/{id}',
        operationId: 'adminUpdateSlot',
        summary: 'Memperbarui kapasitas atau status aktif slot',
        tags: ['Admin - Slots'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID slot', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'capacity', type: 'integer', minimum: 0, maximum: 50, example: 4),
                new OA\Property(property: 'is_active', type: 'boolean', example: false)
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Slot berhasil diperbarui.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 404, description: 'Slot tidak ditemukan.'),
            new OA\Response(response: 422, description: 'Validasi input gagal.')
        ]
    )]
    public function adminUpdateSlot(): void {}

    #[OA\Delete(
        path: '/api/admin/slots/{id}',
        operationId: 'adminDeleteSlot',
        summary: 'Menghapus slot waktu',
        tags: ['Admin - Slots'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID slot', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Slot berhasil dihapus.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 404, description: 'Slot tidak ditemukan.')
        ]
    )]
    public function adminDeleteSlot(): void {}

    #[OA\Get(
        path: '/api/admin/reservations',
        operationId: 'adminListReservations',
        summary: 'Daftar reservasi dengan filter opsional',
        tags: ['Admin - Reservations'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'date', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date', example: '2026-11-01')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['Pending', 'Confirmed', 'Cancelled', 'Completed'])),
            new OA\Parameter(name: 'payment_status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['Pending', 'Paid', 'Refunded'])),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, example: 1))
        ],
        responses: [
            new OA\Response(response: 200, description: 'Daftar reservasi dengan pagination 20 data per halaman.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 422, description: 'Format filter atau nilai status tidak valid.')
        ]
    )]
    public function adminListReservations(): void {}

    #[OA\Get(
        path: '/api/admin/reservations/{id}',
        operationId: 'adminShowReservation',
        summary: 'Detail reservasi untuk admin',
        tags: ['Admin - Reservations'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID reservasi', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Detail reservasi berhasil diambil.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 404, description: 'Reservasi tidak ditemukan.')
        ]
    )]
    public function adminShowReservation(): void {}

    #[OA\Put(
        path: '/api/admin/reservations/{id}',
        operationId: 'adminUpdateReservation',
        summary: 'Mengubah status reservasi dan status pembayaran',
        tags: ['Admin - Reservations'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: 'UUID reservasi', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'status', type: 'string', enum: ['Pending', 'Confirmed', 'Cancelled', 'Completed'], example: 'Confirmed'),
                new OA\Property(property: 'payment_status', type: 'string', enum: ['Pending', 'Paid', 'Refunded'], example: 'Paid')
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'Reservasi berhasil diperbarui.'),
            new OA\Response(response: 401, description: 'Belum login/token tidak valid.'),
            new OA\Response(response: 403, description: 'Hanya admin yang diizinkan.'),
            new OA\Response(response: 404, description: 'Reservasi tidak ditemukan.'),
            new OA\Response(response: 422, description: 'Nilai status tidak valid.')
        ]
    )]
    public function adminUpdateReservation(): void {}
}
