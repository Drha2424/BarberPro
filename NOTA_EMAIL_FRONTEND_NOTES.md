# Catatan Frontend: Email Nota (Struk) Pelanggan

Semua email dikirim oleh backend. Frontend **tidak perlu memanggil API tambahan** untuk mengirim nota.

## 1. Kapan nota dikirim

Aturan berdasarkan metode bayar yang dipilih saat booking (`payment_method` di `POST /api/reservations`):

- **CASH**: nota (email "Reservasi dibuat") langsung dikirim begitu booking berhasil, karena pelanggan membayar di tempat.
- **QRIS**: tidak ada email saat booking. Nota satu-satunya adalah email "Pembayaran diterima", dikirim **sekali** setelah Midtrans mengonfirmasi pembayaran berhasil.
- **Pembatalan**: email "Reservasi dibatalkan" dikirim saat pelanggan membatalkan atau admin mengubah status ke Cancelled.

| Kejadian | Subjek email | Dikirim kapan |
| --- | --- | --- |
| Reservasi dibuat | `Reservasi {kode} berhasil dibuat` | Hanya metode **CASH**, saat `POST /api/reservations` sukses |
| Pembayaran diterima | `Pembayaran reservasi {kode} diterima` | Sekali saat reservasi jadi Paid (webhook QRIS, `?refresh=1`, atau "Konfirmasi Bayar" admin). Tidak dikirim ulang |
| Reservasi dibatalkan | `Reservasi {kode} dibatalkan` | Sekali per pembatalan |

## 2. Saran tampilan di frontend

- Setelah booking **CASH** sukses: tampilkan misalnya "Nota sudah dikirim ke email kamu."
- Setelah booking **QRIS** sukses (sebelum bayar): tampilkan misalnya "Nota akan dikirim ke email setelah pembayaran berhasil."
- Setelah status pembayaran QRIS jadi Paid: boleh tampilkan "Pembayaran berhasil, nota sudah dikirim ke email kamu."

## 3. Isi email

Kode booking, layanan, tanggal, jam (WITA), total, metode bayar, status bayar, status reservasi (dan alasan jika dibatalkan). Email dikirim ke email akun pelanggan, dalam bahasa Indonesia.

## 4. Perilaku penting

- Kalau email gagal terkirim, booking, pembayaran, dan pembatalan **tetap berhasil**. Frontend tidak menerima error karena email.
- Reservasi tanpa akun dilewati tanpa error.
- Tidak ada WhatsApp untuk saat ini.
