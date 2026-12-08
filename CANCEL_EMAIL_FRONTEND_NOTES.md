# Catatan Frontend: Pembatalan Reservasi dan Email Struk

Dokumen ini melengkapi catatan pembayaran QRIS sebelumnya. Isinya fitur baru: pembatalan reservasi oleh pelanggan dan email struk otomatis. Waktu dari API dikirim dalam ISO 8601 zona WITA (`+08:00`).

## 1. Yang ditambahkan

### Route baru
| Method | URL | Auth |
| --- | --- | --- |
| POST | `/api/my-reservations/{id}/cancel` | Bearer token Sanctum (hanya pemilik reservasi) |

### File
| File | Isi |
| --- | --- |
| `app/Services/Payments/ReservationCancellationService.php` | Logika pembatalan oleh pelanggan (transaksi + lock, cancel QRIS di Midtrans). |
| `app/Services/Notifications/ReceiptNotifier.php` | Pengirim email struk (setelah commit, error ditangkap dan dicatat). |
| `app/Mail/ReservationMail.php`, `ReservationCreatedMail.php`, `PaymentReceivedMail.php`, `ReservationCancelledMail.php` | Mailable (implement `ShouldQueue`). |
| `resources/views/emails/*.blade.php` | Template email bahasa Indonesia. |
| `database/migrations/2026_12_09_000000_add_cancellation_columns_to_reservations.php` | Kolom baru `reservations.cancellation_reason` (varchar 255, null) dan `reservations.cancelled_at` (timestamp, null). |
| `tests/Feature/ReservationCancellationTest.php`, `ReceiptEmailTest.php`, `ReceiptMailTransportTest.php` | Test baru. |

Diubah: `routes/api.php`, `ReservationController` (method `cancel`, kirim email saat booking dibuat), `AdminReservationController` (email saat admin mengonfirmasi bayar / membatalkan), `QrisPaymentService` (kirim struk saat transisi ke Paid), `MidtransClient` (`cancel()`), `Payment` (status `cancel_requested`), `Reservation` (relasi `user()`, kolom pembatalan).

### Status pembayaran baru
| Status | Arti | Efek ke reservasi |
| --- | --- | --- |
| `cancel_requested` | **Status internal** (bukan dari Midtrans): reservasi dibatalkan pelanggan tetapi perintah cancel ke Midtrans gagal/tidak terjawab. QR akan kedaluwarsa sendiri. Jika ternyata dibayar, lihat penjelasan `cancel_requested` di bagian 2 | reservasi `Cancelled`, tidak pernah jadi `Paid` |

## 2. Pembatalan reservasi oleh pelanggan

`POST /api/my-reservations/{id}/cancel`

- Auth: Bearer token Sanctum. Hanya pemilik reservasi; reservasi orang lain (termasuk bila yang memanggil admin) dijawab **404**.
- Body (opsional): `{"reason": "Ada keperluan mendadak"}`. `reason` string, maksimal 255 karakter.
- Boleh jika status bukan `Completed`/`Cancelled` **dan** `payment_status` = `Pending`. Yang sudah **Paid** tidak bisa dibatalkan sendiri (refund dilakukan manual oleh admin): 422 dengan pesan agar menghubungi admin. `Refunded`, `Completed`, dan `Cancelled` juga 422.
- Jika ada QR QRIS yang masih `pending`, backend memanggil Midtrans `POST /v2/{order_id}/cancel`.
- Slot jam otomatis terbuka lagi untuk orang lain (hitungan slot mengabaikan reservasi `Cancelled`).
- Admin tetap membatalkan lewat `PUT /api/admin/reservations/{id}` dengan `{"status": "Cancelled"}` (tidak berubah).

Respons 200:
```json
{
  "success": true,
  "message": "Reservasi berhasil dibatalkan.",
  "data": {
    "reservation": {
      "id": "9b1c...", "booking_code": "BP-AB12CD", "status": "Cancelled", "payment_status": "Pending",
      "total_price": 50000, "cancellation_reason": "Ada keperluan mendadak", "cancelled_at": "2026-12-09T10:15:00+08:00"
    },
    "payment": { "order_id": "BP-AB12CD-M4X9K2QZ", "transaction_status": "cancel", "is_paid": false, "...": "..." },
    "payment_cancellation": "cancelled"
  }
}
```
`payment` bernilai `null` bila belum pernah membuat QR. Arti `payment_cancellation`:
| Nilai | Arti |
| --- | --- |
| `none` | Tidak ada QR pending (mis. bayar tunai atau belum membuat QR). |
| `cancelled` | QR berhasil dibatalkan di Midtrans (atau Midtrans mengonfirmasi QR sudah expire/cancel/deny). |
| `cancel_requested` | Midtrans tidak bisa dihubungi atau menolak cancel dan QR masih pending. Reservasi **tetap dibatalkan**. Tampilkan pesan seperti "Jangan bayar QR lama". Jika QR itu tetap dibayar, webhook settlement masuk jalur `needs_review` (reservasi tetap `Cancelled`, `payment_status` tetap `Pending`, dana tercatat di baris payment); admin menindaklanjuti dengan refund manual. |

Kode error:
| HTTP | Kapan | Body |
| --- | --- | --- |
| 401 | Tanpa token | `{"message": "Unauthenticated."}` |
| 404 | Reservasi tidak ada atau bukan milik pemanggil | `{"success": false, "message": "Reservasi tidak ditemukan."}` |
| 409 | Midtrans menolak cancel karena QR **sudah dibayar** (settlement). Reservasi **tidak dibatalkan**; status terbaru diterapkan (reservasi menjadi `Paid`/`Confirmed`) | `{"success": false, "message": "Pembayaran QRIS sudah kami terima, jadi reservasi tidak dibatalkan. ...", "data": {"reservation": {...}, "payment": {...}, "payment_cancellation": "none"}}` |
| 422 | Sudah Paid / Refunded / Completed / Cancelled, atau `reason` tidak valid | `{"message": "Reservasi yang sudah dibayar tidak bisa dibatalkan sendiri. Hubungi admin ...", "errors": {"reservation": ["..."]}}` |
| 429 | Lebih dari 10 permintaan/menit | |

Aturan keamanan pembayaran setelah pembatalan:
- Reservasi `Cancelled` **tidak pernah** menjadi `Paid` lewat webhook atau `?refresh=1`. Settlement yang datang terlambat hanya dicatat pada baris payment (`result: needs_review` di webhook).
- Frontend: setelah 200, hentikan polling dan tutup halaman QR. Setelah 409, muat ulang reservasi dan tampilkan sebagai lunas.

## 3. Email struk ke pelanggan

Email dikirim ke **email akun** pelanggan (`users.email`), dalam bahasa Indonesia, tanggal dan jam dalam WITA:
| Kejadian | Subjek | Dikirim |
| --- | --- | --- |
| Reservasi dibuat | `Reservasi {kode} berhasil dibuat` | Saat `POST /api/reservations` sukses |
| Pembayaran diterima | `Pembayaran reservasi {kode} diterima` | Tepat **sekali** saat reservasi berubah ke Paid: lewat webhook QRIS, `?refresh=1`, atau "Konfirmasi Bayar" admin. Notifikasi duplikat, refresh berulang, atau konfirmasi ulang tidak mengirim ulang |
| Reservasi dibatalkan | `Reservasi {kode} dibatalkan` | Saat pelanggan membatalkan atau admin mengubah status ke Cancelled (sekali per pembatalan) |

Isi: kode booking, layanan, tanggal, jam (WITA), total, metode bayar, status bayar, status reservasi (+ alasan pembatalan). Data **barber/kapster tidak ada** di database saat ini, jadi tidak ditampilkan.

Perilaku:
- Email dikirim **setelah transaksi database commit**. Transaksi yang di-rollback tidak mengirim email.
- Kegagalan email (SMTP mati, dll.) **tidak pernah** menggagalkan booking, pembayaran, atau pembatalan: error dicatat di log (`Email struk gagal dikirim ...`) dan proses lanjut.
- Reservasi tanpa akun (`user_id` kosong) dilewati tanpa error.
- Mailable memakai `ShouldQueue`: mengikuti `QUEUE_CONNECTION`. `sync` = dikirim langsung; `database`/`redis` = butuh queue worker.
- Tidak ada WhatsApp.

## 4. Pengaturan server

`.env` backend (nilai asli jangan di-commit):
```env
MAIL_MAILER=smtp
MAIL_HOST=
MAIL_PORT=
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME="BarberPro"
QUEUE_CONNECTION=database   # atau sync
```
- Dengan `MAIL_MAILER=log` (default pengembangan) email hanya ditulis ke log, tidak benar-benar terkirim.
- Jika `QUEUE_CONNECTION=database`, jalankan worker terus-menerus: `php artisan queue:work` (tanpa worker, email menumpuk di tabel `jobs`). Atau pakai `QUEUE_CONNECTION=sync` (lebih sederhana, tetapi request menunggu SMTP).
- **Key Midtrans harus punya izin cancel.** Sejak perubahan Access Keys 28 Okt 2026, Server Key punya izin per kapabilitas. Di Dashboard Midtrans (Settings → Access Keys → Generate server key) pilih Core API = Write dan kapabilitas **Cancel transaction** (opsional **Expire transaction**). Tanpa izin ini, Midtrans membalas 403 `Access denied` pada `/v2/{order_id}/cancel`; pembatalan tetap berhasil di sisi BarberPro dan QR ditandai `cancel_requested` (QR kedaluwarsa sendiri). Saat ini key sandbox yang dipakai menghasilkan 403 untuk cancel.
- Migrasi baru yang harus dijalankan Richi: `2026_12_07_120000_create_payments_table` (jika belum) dan `2026_12_09_000000_add_cancellation_columns_to_reservations`. Backup `pg_dump` versi 17 dulu, lalu `php artisan migrate` saja. Jangan pernah fresh/refresh/rollback/reset/`--seed` di Supabase. Endpoint pembatalan membutuhkan kolom baru, jadi jalankan migrasi sebelum fitur ini dipakai.

## 5. Referensi

- Cancel transaction: https://docs.midtrans.com/reference/cancel-transaction
- Expire transaction: https://docs.midtrans.com/reference/expire-transaction
