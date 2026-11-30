# BarberPro

API reservasi layanan. Pelanggan dapat melihat layanan aktif, mengecek sisa kapasitas slot pada satu tanggal, mendaftar, masuk, membuat reservasi, dan mengatur ulang kata sandi. Admin dapat melihat ringkasan dashboard, mengelola layanan dan slot waktu, serta mengubah status reservasi lewat dua langkah: konfirmasi pembayaran, lalu penyelesaian.

Nama `BarberPro` ada di `package-lock.json`. `composer.json` masih memakai nama paket `laravel/laravel`. Antarmuka pemesanan tidak ada di repositori ini: halaman web hanya view selamat datang bawaan Laravel, dan aset JavaScript hanya memasang Axios.

## Fitur

Rute API didaftarkan di `routes/api.php`. `bootstrap/app.php` memuat berkas itu lewat `withRouting` tanpa mengubah `apiPrefix`, jadi prefiksnya `api`. Rute yang memakai `{id}` dibatasi `whereUuid`.

### Publik

| Metode | Path | Perilaku |
| --- | --- | --- |
| `GET` | `/api/services` | Daftar layanan dengan `is_active = true`, diurutkan menurut nama. |
| `GET` | `/api/services/{id}` | Detail satu layanan aktif. Jawaban `404` jika tidak ada. |
| `GET` | `/api/slots` | Sisa kapasitas slot aktif untuk query `date` (`Y-m-d`, hari ini atau sesudahnya). |
| `POST` | `/api/register` | Daftar pelanggan. Peran disetel `customer` di server. Batas 5 permintaan per menit. |
| `POST` | `/api/login` | Login. Mengembalikan token Sanctum. Batas 5 permintaan per menit. |
| `POST` | `/api/forgot-password` | Meminta tautan reset. Jawaban selalu sama. Batas 5 permintaan per menit. |
| `POST` | `/api/reset-password` | Mengganti kata sandi dengan token, lalu menghapus token akses pengguna. Batas 5 permintaan per menit. |

Registrasi meminta `name`, `email`, `phone` (8–15 digit, awalan `+` opsional), dan `password` (minimal 8 karakter). Reservasi baru memakai metode pembayaran `CASH` atau `QRIS`, harga dari baris layanan, status `Pending`, dan status pembayaran `Pending`. Kode booking berbentuk `BP-` diikuti 6 karakter acak.

### Setelah login

Grup ini memakai middleware `auth:sanctum`. Kirim token dari login atau registrasi sebagai header `Authorization: Bearer {token}`.

| Metode | Path | Perilaku |
| --- | --- | --- |
| `GET` | `/api/me` | Profil pengguna yang sedang login (`id`, `name`, `email`, `role`). |
| `POST` | `/api/logout` | Menghapus token akses yang sedang dipakai. |
| `POST` | `/api/reservations` | Membuat reservasi pada slot aktif yang masih memiliki kapasitas. Batas 10 permintaan per menit. |
| `GET` | `/api/my-reservations` | Daftar reservasi milik pengguna, 20 baris per halaman. |
| `GET` | `/api/my-reservations/{id}` | Detail satu reservasi milik pengguna. Milik orang lain dijawab `404`. |

### Admin

Grup `/api/admin` memakai `auth:sanctum` dan alias middleware `admin` (`App\Http\Middleware\EnsureAdmin`). Alias itu mengizinkan pengguna yang `role`-nya persis `admin`. Seeder lokal membuat satu akun admin; lihat bagian migrasi.

| Metode | Path | Perilaku |
| --- | --- | --- |
| `GET` | `/api/admin/dashboard` | Ringkasan untuk admin yang sudah login. |
| `GET` | `/api/admin/services` | Semua layanan, termasuk yang nonaktif. |
| `POST` | `/api/admin/services` | Membuat layanan. |
| `PUT` | `/api/admin/services/{id}` | Memperbarui layanan. |
| `DELETE` | `/api/admin/services/{id}` | Menghapus layanan yang belum punya reservasi. Jika sudah punya, jawaban `409`. |
| `GET` | `/api/admin/slots` | Semua slot, diurutkan menurut jam. |
| `POST` | `/api/admin/slots` | Membuat slot (`slot_time` `H:i`, `capacity` 0–50). |
| `PUT` | `/api/admin/slots/{id}` | Mengubah kapasitas atau `is_active`. |
| `DELETE` | `/api/admin/slots/{id}` | Menghapus slot. |
| `GET` | `/api/admin/reservations` | Daftar reservasi, 20 baris per halaman. Filter opsional: `date`, `status`, `payment_status`. |
| `GET` | `/api/admin/reservations/{id}` | Detail satu reservasi. |
| `PUT` | `/api/admin/reservations/{id}` | Mengubah `status` dan/atau `payment_status` saja, dengan aturan dua langkah di bawah. |

Nilai `status` reservasi: `Pending`, `Confirmed`, `Cancelled`, `Completed`. Nilai `payment_status`: `Pending`, `Paid`, `Refunded`. Label tampilan seperti `Selesai` atau `Belum dibayar` ditolak dengan `422`.

`GET /api/admin/dashboard` memakai `DashboardController::index`. Tanggal "hari ini" dihitung dengan `Asia/Makassar` (`DashboardController::BUSINESS_TIMEZONE`), tidak mengikuti UTC. Isi `data`:

| Field | Isi |
| --- | --- |
| `total_reservations` | Jumlah semua reservasi. |
| `total_sales` | Jumlah `total_price` yang `payment_status`-nya `Paid` dan `status`-nya bukan `Cancelled`. Bilangan utuh dikembalikan sebagai integer. |
| `today.date` | Tanggal kalender `Asia/Makassar` (`Y-m-d`). |
| `today.count` | Jumlah reservasi pada tanggal itu. |
| `today.reservations` | Semua status pada tanggal itu, urut `booking_time` lalu `id`. Tiap baris: `id`, `customer_name`, `booking_date`, `booking_time`, `service` (`id`, `name`, atau `null`), `payment_status`, `status`. |

`PUT /api/admin/reservations/{id}` lewat `UpdateReservationRequest`:

1. Konfirmasi bayar: `{ "payment_status": "Paid" }`. Hanya jika status masih `Pending` atau `Confirmed` dan `payment_status` masih `Pending`. Status tidak menjadi `Completed`. Jika `status` tidak dikirim dan reservasi masih `Pending`, status naik menjadi `Confirmed`.
2. Selesai: `{ "status": "Completed" }`. Hanya jika `payment_status` sudah `Paid`. Selain itu jawaban `422`. Mengirim `Paid` dan `Completed` sekaligus juga `422`.

### Web

| Metode | Path | Perilaku |
| --- | --- | --- |
| `GET` | `/` | View Blade `welcome` (halaman selamat datang bawaan Laravel). |
| `GET` | `/up` | Endpoint kesehatan yang didaftarkan di `bootstrap/app.php`. |

Paket Sanctum juga mendaftarkan `GET /sanctum/csrf-cookie` dari service provider-nya. Controller di `app/` menerbitkan token lewat `createToken`, dan `config/sanctum.php` tidak dipublikasikan di repositori. Tabel token ada di migrasi `0001_01_01_000003_create_personal_access_tokens_table.php` dan memakai `uuidMorphs('tokenable')`.

## Tech stack

Versi constraint diambil dari `composer.json` dan `package.json`. Versi terkunci diambil dari `composer.lock` dan `package-lock.json`.

| Komponen | Constraint | Versi terkunci |
| --- | --- | --- |
| PHP | `^8.2` | — |
| Laravel (`laravel/framework`) | `^12.0` | `v12.69.2` |
| Laravel Sanctum | `^4.3` | `v4.3.3` |
| Laravel Tinker | `^2.10.1` | `v2.11.1` |
| Eloquent dan migrasi Artisan | bagian dari `laravel/framework` | sama dengan framework |
| PHPUnit | `^11.5.3` | `11.5.56` |
| Laravel Pint | `^1.13` | `v1.30.4` |
| Laravel Pail | `^1.2.2` | `v1.2.7` |
| Laravel Sail | `^1.41` | `v1.68.0` |
| Collision | `^8.6` | `v8.9.5` |
| Faker | `^1.23` | `v1.24.1` |
| Mockery | `^1.6` | `1.6.15` |
| Vite | `^6.0.11` | `6.4.4` |
| `laravel-vite-plugin` | `^1.2.0` | `1.3.0` |
| Tailwind CSS | `^4.0.0` | `4.3.3` |
| `@tailwindcss/vite` | `^4.0.0` | `4.3.3` |
| Axios | `^1.7.4` | `1.20.0` |
| concurrently | `^9.0.1` | `9.2.4` |

ORM yang dipakai model adalah Eloquent. Migrasi dijalankan dengan Artisan. Koneksi bawaan di `.env.example` dan `config/database.php` adalah SQLite. Koneksi `mysql`, `mariadb`, `pgsql`, dan `sqlsrv` juga didefinisikan di `config/database.php`.

`laravel/sail` terpasang sebagai dependensi dev. Berkas `docker-compose.yml` tidak ada, jadi Sail belum dikonfigurasi di repositori ini.

## Prasyarat

- PHP `^8.2`.
- Composer 2.2 atau lebih baru. `laravel/framework` di `composer.lock` mensyaratkan `composer-runtime-api: ^2.2`.
- Ekstensi PHP yang disyaratkan framework di `composer.lock`: `ctype`, `filter`, `hash`, `mbstring`, `openssl`, `session`, `tokenizer`. Sanctum mensyaratkan `json`. Koneksi SQLite bawaan membutuhkan `pdo_sqlite`.
- Node.js yang diterima Vite 6.4.4, menurut kolom `engines` di `package-lock.json`: `^18.0.0 || ^20.0.0 || >=22.0.0`, plus npm. `package.json` sendiri tidak mengisi `engines`.
- Untuk konfigurasi bawaan, server basis data terpisah tidak diperlukan. Berkas SQLite dibuat secara lokal. Server MySQL, MariaDB, PostgreSQL, atau SQL Server hanya diperlukan jika `DB_CONNECTION` diganti ke koneksi yang sesuai.

## Setup lokal

```bash
git clone https://github.com/Drha2424/BarberPro.git
cd BarberPro
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install
```

`composer install` pada clone tidak menyalin `.env` dan tidak membuat kunci aplikasi. Hook `post-root-package-install` serta `post-create-project-cmd` di `composer.json` hanya berjalan pada `composer create-project`. Hook itu, bila terpicu, menyalin `.env.example`, menjalankan `php artisan key:generate`, membuat `database/database.sqlite` jika belum ada, lalu `php artisan migrate --graceful`.

`database/.gitignore` mengabaikan `*.sqlite*`, jadi berkas basis data tidak ikut ter-commit. `touch` di atas mengisi path bawaan SQLite (`database/database.sqlite`) karena `DB_DATABASE` di `.env.example` dikomentari. `php artisan migrate` membuat tabel pengguna, layanan, slot, reservasi, token Sanctum, session, cache, dan antrean. Jangan memublikasikan migrasi Sanctum dari paket: berkas di repo sudah memakai `uuidMorphs`.

### Contoh kunci `.env`

Nilai di bawah ini placeholder, disalin dari `.env.example`. Jangan menaruh rahasia sungguhan di berkas contoh.

```env
APP_NAME=Laravel
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://localhost
APP_TIMEZONE=Asia/Makassar

DB_CONNECTION=sqlite
# DB_HOST=127.0.0.1
# DB_PORT=3306
# DB_DATABASE=laravel
# DB_USERNAME=root
# DB_PASSWORD=

SESSION_DRIVER=database
QUEUE_CONNECTION=database
CACHE_STORE=database

MAIL_MAILER=log
MAIL_SCHEME=null
MAIL_HOST=127.0.0.1
MAIL_PORT=2525
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_FROM_ADDRESS="hello@example.com"
MAIL_FROM_NAME="${APP_NAME}"
```

`APP_TIMEZONE` di `.env.example` dan bawaan `config/app.php` adalah `Asia/Makassar`. Dashboard mengunci timezone yang sama di konstanta `BUSINESS_TIMEZONE`.

`SESSION_DRIVER`, `QUEUE_CONNECTION`, dan `CACHE_STORE` memakai `database`, jadi migrasi `sessions`, `cache`, dan `jobs` perlu sudah jalan sebelum fitur itu dipakai.

`MAIL_MAILER=log` menulis email reset kata sandi ke log (`storage/logs`), bukan ke SMTP. `App\Providers\AppServiceProvider` menyusun URL reset dari `config('app.frontend_url')`:

```text
{FRONTEND_URL}/reset-password?token={token}&email={email}
```

`config/app.php` membaca `env('FRONTEND_URL', 'http://localhost:5173')`. Kunci `FRONTEND_URL` tidak ada di `.env.example`. Jika tidak diisi, nilainya `http://localhost:5173`.

`config/cors.php` mengizinkan origin `http://localhost:5173` dan `http://127.0.0.1:5173` sebagai nilai tetap, serta path `api/*` dan `sanctum/csrf-cookie`. `supports_credentials` bernilai `false`.

`.env.example` juga memuat kunci Redis, Memcached, dan AWS. Dengan nilai bawaan saat ini (`CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `FILESYSTEM_DISK=local`, `BROADCAST_CONNECTION=log`), kode aplikasi tidak memakai server itu.

## Migrasi basis data

Perintah berikut adalah perintah Artisan dari `laravel/framework` untuk database lokal/development (SQLite bawaan di atas). `composer.json` tidak mendefinisikan skrip migrasi sendiri. Perintah yang menghapus tabel atau menjalankan seeder hanya untuk lingkungan itu. Untuk Supabase, lihat [Database Supabase (produksi)](#database-supabase-produksi).

```bash
php artisan migrate
php artisan db:seed
php artisan migrate --seed
php artisan migrate:rollback
php artisan migrate:fresh
php artisan migrate:fresh --seed
```

| Perintah | Perilaku |
| --- | --- |
| `php artisan migrate` | Menjalankan migrasi yang belum tercatat. Pada Supabase, hanya setelah cadangan. Lihat bagian produksi. |
| `php artisan db:seed` | Menjalankan `Database\Seeders\DatabaseSeeder`. Hanya untuk database lokal/development. |
| `php artisan migrate --seed` | Migrasi, lalu seeder yang sama. Hanya untuk database lokal/development. |
| `php artisan migrate:rollback` | Mengembalikan batch migrasi terakhir. Hanya untuk database lokal/development. |
| `php artisan migrate:fresh` | Menghapus semua tabel lalu menjalankan seluruh migrasi dari awal. Hanya untuk database lokal/development. |
| `php artisan migrate:fresh --seed` | Sama seperti `migrate:fresh`, lalu menjalankan seeder. Hanya untuk database lokal/development. |

`php artisan migrate:rollback`, `migrate:reset`, `migrate:refresh`, `migrate:fresh`, dan `db:wipe` hanya untuk database lokal/development.

Setiap tabel dibuat lewat `App\Database\MigrationLedger` jika belum ada. Objek yang benar-benar dibuat dicatat di tabel `migration_created_objects`. `down()` hanya menjatuhkan objek yang tercatat untuk migrasi itu, bukan tabel bisnis yang sudah ada sebelumnya.

| Berkas | Yang dilakukan |
| --- | --- |
| `0001_01_01_000000_create_users_table.php` | `users` (UUID, `phone`, `role` default `customer`), `password_reset_tokens`, `sessions` |
| `0001_01_01_000001_create_cache_table.php` | `cache`, `cache_locks` |
| `0001_01_01_000002_create_jobs_table.php` | `jobs`, `job_batches`, `failed_jobs` |
| `0001_01_01_000003_create_personal_access_tokens_table.php` | `personal_access_tokens` dengan `uuidMorphs('tokenable')` |
| `0001_01_01_000004_create_services_table.php` | `services` |
| `0001_01_01_000005_create_time_slots_table.php` | `time_slots` |
| `0001_01_01_000006_create_reservations_table.php` | `reservations` (`user_id` dan `payment_method` boleh null) |
| `2026_11_30_120000_align_existing_schema.php` | Menambah `users.email_verified_at`, `users.remember_token`, dan index yang belum ada. Tidak mengubah tipe id atau panjang varchar yang sudah terpakai. |
| `2026_11_30_120100_enable_row_level_security.php` | Hanya pada `pgsql`: `ENABLE ROW LEVEL SECURITY` untuk tabel di skema saat ini yang RLS-nya masih mati. `down()` kosong. |

`database/seeders/DatabaseSeeder.php` idempoten: `firstOrCreate` menurut email. Akun yang sudah ada tidak diubah dan tidak digandakan. Model `User` memakai `HasFactory`. Kata sandi di seeder adalah string `password` (di-hash lewat cast model) dan hanya untuk lingkungan lokal:

| Email | Nama | Peran | Telepon |
| --- | --- | --- | --- |
| `test@example.com` | Test User | `customer` | `081234567890` |
| `admin@barberpro.test` | Admin Bisma | `admin` | `081298765432` |

## Database Supabase (produksi)

Produksi BarberPro memakai Postgres di Supabase dan sudah berisi data nyata. `php artisan migrate` melewati tabel yang sudah ada dan hanya membuat objek yang belum ada (`sessions`, `cache`, `jobs`, `migrations`, `migration_created_objects`, serta kolom atau index yang kurang). `.env.example` memakai driver `database` untuk session, cache, dan antrean.

Jangan menaruh ref proyek, host, atau kata sandi sungguhan di repo. Salin string dari tombol Connect di dashboard. Host pooler tidak bisa ditebak dari nama region. Contoh yang dikomentari ada di `.env.example`.

Migrasi `2026_11_30_120100_enable_row_level_security.php` menyalakan RLS tanpa policy pada tabel di skema saat ini yang RLS-nya masih mati, termasuk tabel Laravel baru (`sessions`, `cache`, `jobs`, `migrations`, dan tabel sejenis). Tanpa policy, tabel itu tidak terbuka lewat Supabase Data API. Peran `postgres` yang dipakai Laravel melewati RLS selama tidak `FORCE`. Jangan menonaktifkan RLS. `down()` migrasi itu sengaja kosong.

### Jangan dijalankan pada Supabase

> **JANGAN jalankan perintah ini pada database Supabase.** Perintah itu menghapus tabel yang sudah ada, atau menambah pengguna uji di atas data nyata:
>
> - `php artisan migrate:fresh`
> - `php artisan migrate:refresh`
> - `php artisan migrate:reset`
> - `php artisan migrate:rollback`
> - `php artisan db:wipe`
> - `php artisan db:seed`, termasuk `php artisan migrate --seed` dan `php artisan migrate:fresh --seed`
>
> `migrate:fresh`, `migrate:refresh`, dan `db:wipe` menghapus seluruh tabel, termasuk data yang sudah ada. `migrate:rollback` dan `migrate:reset` melepas objek yang tercatat di `migration_created_objects` (tabel, kolom, atau index yang migrasi itu sendiri buat, misalnya `sessions`, `cache`, `jobs`, atau `email_verified_at`). Seeder utuh menambah `test@example.com` dan `admin@barberpro.test` jika email itu belum ada. Email yang sudah ada tidak diubah, tetapi seeder tetap tidak dijalankan di Supabase.

Perintah di atas hanya untuk database lokal/development.

### Koneksi

Server aplikasi memakai session pooler, port `5432`. `php artisan migrate` dan `pg_dump` memakai koneksi langsung, port `5432`. Jangan memakai pooler transaksi (port `6543`) untuk migrate atau dump.

Ekstensi PHP yang diperlukan koneksi ini: `pdo_pgsql`.

Koneksi `pgsql` di `config/database.php` membaca `env('DB_SSLMODE', 'require')`. Di produksi, tulis `DB_SSLMODE=require` secara eksplisit di `.env`. Jangan mengandalkan nilai bawaan config. Contoh URL di bawah juga memasang `sslmode=require`.

Server aplikasi (session pooler):

```env
DB_CONNECTION=pgsql
DB_HOST=aws-0-<region>.pooler.supabase.com
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=postgres.<project-ref>
DB_PASSWORD=<password>
DB_SSLMODE=require
DB_URL=pgsql://postgres.<project-ref>:<password>@aws-0-<region>.pooler.supabase.com:5432/postgres?sslmode=require
```

Migrate dan `pg_dump` (koneksi langsung). Ganti `.env` ke nilai ini hanya selama cadangan dan migrate, lalu kembalikan server aplikasi ke session pooler:

```env
DB_CONNECTION=pgsql
DB_HOST=db.<project-ref>.supabase.co
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=postgres
DB_PASSWORD=<password>
DB_SSLMODE=require
DB_URL=pgsql://postgres:<password>@db.<project-ref>.supabase.co:5432/postgres?sslmode=require
```

`<project-ref>`, `<region>`, dan `<password>` placeholder. Jangan menyalin contoh ini ke git.

### Cadangan, lalu migrate

Lakukan cadangan sebelum `migrate` apa pun. Simpan berkas cadangan di luar Supabase dan di luar repo.

1. Di dashboard Supabase, buka Database lalu Backups. Paket gratis tidak menjamin cadangan harian; jika cadangan otomatis tidak ada, ekspor manual di bawah wajib. Dokumentasi: [Database Backups](https://supabase.com/docs/guides/platform/backups).
2. Dump dengan `pg_dump` lokal versi 17 atau lebih baru. Supabase menjalankan Postgres 17. Versi `pg_dump` yang lebih lama berhenti dengan ketidakcocokan versi server dan tidak menghasilkan berkas cadangan.

Host langsung `db.<project-ref>.supabase.co` hanya IPv6 secara bawaan. Jika jaringan tidak punya IPv6, jalankan dump lewat session pooler pada port `5432` (bukan pooler transaksi port `6543`).

Koneksi langsung:

```bash
pg_dump "postgresql://postgres:<password>@db.<project-ref>.supabase.co:5432/postgres?sslmode=require" \
  --format=custom --no-owner --no-acl \
  -f barberpro-backup.dump
```

Session pooler, jika tidak ada IPv6:

```bash
pg_dump "postgresql://postgres.<project-ref>:<password>@aws-0-<region>.pooler.supabase.com:5432/postgres?sslmode=require" \
  --format=custom --no-owner --no-acl \
  -f barberpro-backup.dump
```

Setelah cadangan, dengan `.env` pada koneksi langsung:

```bash
php artisan migrate
```

Jangan menambahkan `--seed`. Setelah migrate selesai, arahkan kembali proses aplikasi ke session pooler (port `5432`).

## Menjalankan aplikasi

Skrip yang benar-benar didefinisikan:

| Sumber | Skrip | Perintah yang dijalankan |
| --- | --- | --- |
| `composer.json` | `composer dev` | `php artisan serve`, `php artisan queue:listen --tries=1`, `php artisan pail --timeout=0`, dan `npm run dev` lewat `npx concurrently` |
| `package.json` | `npm run dev` | `vite` |
| `package.json` | `npm run build` | `vite build` |

Jalankan seluruh proses pengembangan (perlu dependensi Composer, termasuk dev, dan `npm install`):

```bash
composer dev
```

Server HTTP saja:

```bash
php artisan serve
```

Aset frontend terpisah, dari `vite.config.js` (masukan `resources/css/app.css` dan `resources/js/app.js`):

```bash
npm run dev
npm run build
```

`resources/views/welcome.blade.php` memuat Vite hanya jika `public/build/manifest.json` atau `public/hot` ada. Jika keduanya tidak ada, view itu memakai blok CSS yang sudah tertulis di berkasnya. `public/build` diabaikan `.gitignore`.

Direktori `app/` tidak berisi kelas job. `composer dev` tetap menjalankan `queue:listen` karena `QUEUE_CONNECTION=database`.

### Tes

`composer.json` tidak memiliki skrip `test`. Yang ada adalah PHPUnit `11.5.56` dan `phpunit.xml`.

```bash
php artisan test
./vendor/bin/phpunit
```

`php artisan test` disediakan adapter Laravel dari `nunomaduro/collision` (dependensi dev).

`phpunit.xml` mengunci tes ke SQLite memori (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`), mengisi `APP_KEY` tes, dan men-set `DB_SSLMODE=prefer`. `CACHE_STORE` serta `SESSION_DRIVER` disetel `array`, `QUEUE_CONNECTION` disetel `sync`, dan `MAIL_MAILER` disetel `array`. `.env.testing` mengisi `APP_TIMEZONE=Asia/Makassar` dan `DB_SSLMODE=prefer`. Berkas itu tidak berisi URL Postgres.

Tes yang ada:

- `tests/Feature/ExampleTest.php` meminta `GET /` dan mengharapkan status `200`.
- `tests/Feature/AdminDashboardTest.php` memakai `RefreshDatabase`: tamu `401`, non-admin `403`, dan admin menerima agregat serta daftar hari ini.
- `tests/Feature/AdminReservationUpdateTest.php` memakai `RefreshDatabase`: konfirmasi bayar tidak menyelesaikan reservasi, selesai setelah `Paid` berhasil, dan selesai sebelum `Paid` atau kedua langkah sekaligus mengembalikan `422`.
- `tests/Feature/ExistingDatabaseMigrateTest.php` memasang skema lama lalu menjalankan `migrate` dua kali. Rollback hanya melepas objek yang migrasi itu buat. Pemeriksaan bentuk kolom Postgres dan RLS tanpa policy berjalan hanya jika driver koneksi tes adalah `pgsql`.
- `tests/Unit/ExampleTest.php` hanya memanggil `assertTrue(true)` dan mewarisi `PHPUnit\Framework\TestCase`, jadi tidak mem-boot aplikasi.

Untuk Postgres lokal, ubah `DB_CONNECTION` (dan kunci `DB_*` yang menyertainya) di `phpunit.xml` ke basis data lokal itu. Perintah bawaan di atas tetap memakai SQLite dan tidak menyentuh Supabase.

Pint terpasang (`laravel/pint` `v1.30.4`) dan dapat dijalankan dengan `./vendor/bin/pint`. Tidak ada skrip Composer untuk itu.

## Struktur folder

```text
.
├── app
│   ├── Database                     # MigrationLedger, catatan migration_created_objects
│   ├── Http
│   │   ├── Controllers/Api          # controller JSON: auth, layanan, reservasi, dashboard, reset kata sandi
│   │   │   └── Admin                # controller layanan, slot, dan reservasi untuk admin
│   │   ├── Middleware               # EnsureAdmin, alias rute "admin"
│   │   └── Requests/Admin           # UpdateReservationRequest, dua langkah status reservasi
│   ├── Models                       # User, Service, TimeSlot, Reservation
│   └── Providers                    # URL reset kata sandi di AppServiceProvider
├── bootstrap                        # bootstrap aplikasi; alias middleware didaftarkan di app.php
├── config                           # konfigurasi framework, termasuk database, auth, cors, dan mail
├── database
│   ├── factories                    # UserFactory, termasuk state admin()
│   ├── migrations                   # skema UUID berpenjaga, penyesuaian kolom, dan RLS Postgres
│   └── seeders                      # DatabaseSeeder idempoten
├── public                           # front controller index.php
├── resources
│   ├── css                          # app.css, Tailwind v4
│   ├── js                           # app.js dan bootstrap.js (Axios)
│   └── views                        # welcome.blade.php
├── routes
│   ├── api.php                      # rute API reservasi
│   ├── web.php                      # GET / ke view welcome
│   └── console.php                  # perintah Artisan "inspire"
├── storage                          # log, cache, sesi, dan view terkompilasi
└── tests
    ├── Feature                      # dashboard, pembaruan reservasi, migrasi pada skema yang sudah ada
    ├── Fixtures                     # legacy_public_schema.sql untuk tes Postgres
    └── Unit                         # contoh tes assertTrue
```

## Lisensi

`composer.json` menyatakan lisensi MIT. Itu lisensi kerangka Laravel pada skeleton ini.
