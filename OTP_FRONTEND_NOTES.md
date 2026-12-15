# Catatan Frontend: Verifikasi Email dengan OTP

Dokumen ini untuk teman frontend Richi. Semua endpoint memakai prefix `/api` dan respons JSON.
Kirim header `Accept: application/json`. Endpoint yang butuh login memakai `Authorization: Bearer <token>`.

## Ringkasan aturan

- Setelah registrasi, backend mengirim **kode OTP 6 digit** ke email user. Di development `MAIL_MAILER=log`, jadi email hanya ditulis ke `storage/logs/laravel.log`.
- OTP berlaku **10 menit** (600 detik), maksimal **5 kali salah**. Setelah 5 kali salah kode dibatalkan, dan kode yang benar pun ditolak sampai user minta kode baru.
- **Kirim ulang** baru bisa setelah **60 detik** sejak kode terakhir dikirim (termasuk kode yang dikirim saat registrasi atau saat login akun belum terverifikasi).
- Kode baru **membatalkan** kode lama.
- **Registrasi tidak lagi memberikan token.** Token Sanctum baru diberikan setelah OTP berhasil diverifikasi.
- User yang belum verifikasi **tidak bisa login** dan **tidak bisa booking**. Token lama milik akun yang belum verifikasi juga ditolak di endpoint booking/reservasi/pembayaran/admin dengan `403 EMAIL_NOT_VERIFIED`.
- Akun lama (`email_verified_at` masih null) wajib verifikasi OTP saat login berikutnya.
- **Admin juga wajib verifikasi** (keputusan sementara, menunggu konfirmasi Richi).
- Gagal kirim email tidak membuat error 500. Registrasi tetap `201` dengan `otp_sent: false`; user bisa memakai kirim ulang.

## Alur layar

### A. Registrasi
1. Layar **Daftar** → `POST /api/register`.
2. Jika `201`: simpan email, buka layar **Verifikasi OTP**. Mulai hitung mundur kirim ulang dari `resend_available_in` (60).
   - Jika `otp_sent: false`: tampilkan "Kode gagal dikirim, coba kirim ulang" (tombol kirim ulang tetap mengikuti hitung mundur).
3. User memasukkan 6 digit → `POST /api/email/verify-otp`.
   - `200`: simpan `data.token`, user sudah login → lanjut ke Beranda.
   - `OTP_INVALID`: tampilkan pesan + `attempts_remaining` jika ada.
   - `OTP_EXPIRED` / `OTP_ATTEMPTS_EXCEEDED`: arahkan user menekan **Kirim ulang kode**.
4. Tombol **Kirim ulang kode** → `POST /api/email/resend-otp`. Nonaktif selama hitung mundur. Jika `429 OTP_RESEND_COOLDOWN`, set ulang hitung mundur dari `retry_after`.

### B. Login akun belum terverifikasi (termasuk akun lama)
1. Layar **Login** → `POST /api/login`.
2. Jika `403` dengan `code: "EMAIL_NOT_VERIFIED"`: buka layar **Verifikasi OTP** dengan `email` dari respons.
   - `otp_sent: true`: kode baru baru saja dikirim.
   - `otp_cooldown: true`: kode sebelumnya masih berlaku/baru dikirim; minta user cek email (termasuk folder spam).
   - `otp_sent: false` dan `otp_cooldown: false`: pengiriman gagal; sarankan kirim ulang setelah hitung mundur.
   - Hitung mundur kirim ulang mulai dari `retry_after`.
3. Lanjut seperti A.3–A.4. Setelah verifikasi, token langsung diberikan, jadi tidak perlu login ulang.
4. `401` berarti email atau password salah (tidak memberi tahu status verifikasi).

### C. Token lama ditolak
Jika endpoint booking/reservasi/pembayaran/admin menjawab `403 EMAIL_NOT_VERIFIED`, arahkan ke layar OTP dengan `email` dari respons, lalu panggil `POST /api/email/resend-otp` bila perlu.

## Endpoint

### 1. Registrasi — `POST /api/register`
Throttle: 5 request/menit per IP.

Request:
```json
{
  "name": "Budi",
  "email": "budi@example.com",
  "phone": "+628123456789",
  "password": "Rahasia123"
}
```

Respons `201`:
```json
{
  "success": true,
  "message": "Registrasi berhasil. Kode OTP telah dikirim ke email Anda.",
  "data": {
    "user": { "id": "uuid", "name": "Budi", "email": "budi@example.com", "role": "customer" },
    "email_verified": false,
    "verification_required": true,
    "otp_sent": true,
    "otp_expires_in": 600,
    "resend_available_in": 60
  }
}
```

Jika email gagal dikirim tetap `201`, dengan `otp_sent: false` dan pesan "Registrasi berhasil, tetapi kode OTP gagal dikirim. Silakan gunakan kirim ulang OTP."

Error `422`: validasi gagal (email sudah terdaftar, nomor telepon tidak valid, password kurang dari 8 karakter). `429`: throttle.

> Perubahan perilaku: sebelumnya registrasi mengembalikan `data.token`. Sekarang tidak ada token.

### 2. Verifikasi OTP — `POST /api/email/verify-otp`
Publik. Throttle: 10 request/menit per IP.

Request:
```json
{ "email": "budi@example.com", "otp": "042317" }
```
`otp` harus string 6 digit (kirim sebagai string agar angka 0 di depan tidak hilang).

Respons `200`:
```json
{
  "success": true,
  "message": "Email berhasil diverifikasi.",
  "data": {
    "token": "1|xxxxxxxx",
    "user": { "id": "uuid", "name": "Budi", "email": "budi@example.com", "role": "customer", "email_verified": true }
  }
}
```

Kode salah (`422`):
```json
{
  "success": false,
  "code": "OTP_INVALID",
  "message": "Kode OTP salah atau tidak berlaku. Periksa kode atau minta kode baru.",
  "attempts_remaining": 4
}
```
Untuk email yang tidak terdaftar, tidak punya kode aktif, atau kodenya sudah dipakai, responsnya sama tetapi tanpa `attempts_remaining`.

Kedaluwarsa (`422`):
```json
{ "success": false, "code": "OTP_EXPIRED", "message": "Kode OTP sudah kedaluwarsa. Silakan minta kode baru." }
```

Batas percobaan (`422`):
```json
{ "success": false, "code": "OTP_ATTEMPTS_EXCEEDED", "message": "Terlalu banyak kode salah. Silakan minta kode baru.", "attempts_remaining": 0 }
```

### 3. Kirim ulang OTP — `POST /api/email/resend-otp`
Publik. Throttle: 5 request/menit per IP.

Request:
```json
{ "email": "budi@example.com" }
```

Respons `200` (selalu sama untuk email terdaftar, tidak terdaftar, atau sudah terverifikasi):
```json
{
  "success": true,
  "message": "Jika email terdaftar dan belum diverifikasi, kode OTP baru telah dikirim.",
  "data": { "email": "budi@example.com", "otp_expires_in": 600, "resend_available_in": 60 }
}
```

Masih cooldown (`429`, header `Retry-After`):
```json
{ "success": false, "code": "OTP_RESEND_COOLDOWN", "message": "Tunggu sebentar sebelum meminta kode OTP baru.", "retry_after": 42 }
```
Cooldown juga sama untuk email yang tidak terdaftar, jadi tidak bisa dipakai untuk menebak email.

### 4. Login — `POST /api/login`
Throttle: 5 request/menit per IP.

Berhasil (`200`): sama seperti sebelumnya, `data.token` + `data.user`.

Password benar tetapi belum verifikasi (`403`):
```json
{
  "success": false,
  "code": "EMAIL_NOT_VERIFIED",
  "message": "Email belum diverifikasi. Kode OTP telah dikirim ke email Anda.",
  "email": "budi@example.com",
  "otp_sent": true,
  "otp_cooldown": false,
  "retry_after": 60,
  "otp_expires_in": 600
}
```
Jika masih cooldown: `otp_sent: false`, `otp_cooldown: true`, `retry_after` = sisa detik. Jika kirim email gagal: `otp_sent: false`, `otp_cooldown: false`.
Tidak ada token pada respons ini. Status ini hanya muncul jika password benar.

Password/email salah (`401`): `{ "success": false, "message": "Email atau password salah." }`.

### 5. Endpoint yang dilindungi
Semua endpoint login selain `GET /api/me` dan `POST /api/logout` menolak akun belum terverifikasi:
`POST /api/reservations`, `GET /api/my-reservations`, `GET /api/my-reservations/{id}`, `POST /api/my-reservations/{id}/cancel`, endpoint QRIS, dan semua `/api/admin/*`.

`403`:
```json
{
  "success": false,
  "code": "EMAIL_NOT_VERIFIED",
  "message": "Email belum diverifikasi. Silakan verifikasi dengan kode OTP.",
  "email": "budi@example.com"
}
```

## Daftar kode error

| HTTP | code | Arti | Tindakan frontend |
|---|---|---|---|
| 401 | – | Email atau password salah | Tampilkan pesan login gagal |
| 403 | `EMAIL_NOT_VERIFIED` | Akun belum verifikasi email | Buka layar OTP |
| 422 | `OTP_INVALID` | Kode salah / tidak berlaku | Tampilkan pesan, lihat `attempts_remaining` |
| 422 | `OTP_EXPIRED` | Kode lewat 10 menit | Tawarkan kirim ulang |
| 422 | `OTP_ATTEMPTS_EXCEEDED` | 5 kali salah, kode dibatalkan | Tawarkan kirim ulang |
| 422 | – | Validasi input (format email/otp) | Tampilkan `errors` |
| 429 | `OTP_RESEND_COOLDOWN` | Kirim ulang terlalu cepat | Hitung mundur dari `retry_after` |
| 429 | – | Throttle per IP | Minta user menunggu sebentar |

## Catatan trade-off
- Kirim ulang sengaja memberi respons identik untuk semua email agar tidak membocorkan email terdaftar. Konsekuensinya frontend tidak bisa tahu apakah email benar-benar terkirim.
- Verifikasi untuk email tak dikenal mengembalikan `OTP_INVALID` yang sama.
- Registrasi tetap memberi tahu jika email sudah terdaftar (`422`), sama seperti sebelumnya.
