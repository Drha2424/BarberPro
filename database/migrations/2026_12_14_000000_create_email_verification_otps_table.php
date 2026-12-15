<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEY = '2026_12_14_000000_create_email_verification_otps_table';

    /**
     * Tabel baru untuk kode OTP verifikasi email. Aditif saja:
     * tidak mengubah tabel atau baris lama, dan TIDAK mengisi email_verified_at.
     * Satu baris per email (dinormalkan huruf kecil). Baris juga dibuat untuk
     * email yang tidak terdaftar / sudah terverifikasi saat kirim ulang, supaya
     * cooldown dan respons kirim ulang sama (tidak membocorkan email terdaftar).
     */
    public function up(): void
    {
        MigrationLedger::createTableIfMissing(self::KEY, 'email_verification_otps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email')->unique();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            // Hash bcrypt dari kode 6 digit; null jika tidak ada kode aktif.
            $table->string('code_hash')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });

        $this->enableRowLevelSecurity();
    }

    /**
     * Hanya menjatuhkan tabel jika migrasi ini sendiri yang membuatnya.
     */
    public function down(): void
    {
        MigrationLedger::dropTableIfCreated(self::KEY, 'email_verification_otps');
    }

    /**
     * Sama seperti payments: tanpa policy dan tanpa FORCE, sehingga anon/authenticated
     * lewat Data API ditolak, sedangkan peran yang dipakai Laravel tetap bisa akses.
     */
    private function enableRowLevelSecurity(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $enabled = DB::selectOne(
            "select c.relrowsecurity as enabled
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema()
               and c.relkind = 'r'
               and c.relname = 'email_verification_otps'"
        );

        if ($enabled !== null && ! $enabled->enabled) {
            DB::statement('ALTER TABLE "email_verification_otps" ENABLE ROW LEVEL SECURITY');
        }
    }
};
