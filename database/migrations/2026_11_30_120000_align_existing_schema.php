<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const KEY = '2026_11_30_120000_align_existing_schema';

    /**
     * Tambahan saja untuk database yang tabelnya sudah ada.
     * Tidak mengubah tipe id, nullability, atau panjang varchar yang sudah terpakai.
     */
    public function up(): void
    {
        MigrationLedger::addColumnIfMissing(self::KEY, 'users', 'email_verified_at', function (Blueprint $table) {
            $table->timestamp('email_verified_at')->nullable();
        });

        MigrationLedger::addColumnIfMissing(self::KEY, 'users', 'remember_token', function (Blueprint $table) {
            $table->rememberToken();
        });

        MigrationLedger::addIndexIfMissing(self::KEY, 'reservations', 'booking_date', 'reservations_booking_date_index');
        MigrationLedger::addIndexIfMissing(self::KEY, 'reservations', 'status', 'reservations_status_index');
        MigrationLedger::addIndexIfMissing(self::KEY, 'reservations', 'payment_status', 'reservations_payment_status_index');
        MigrationLedger::addIndexIfMissing(self::KEY, 'personal_access_tokens', 'expires_at', 'personal_access_tokens_expires_at_index');
    }

    /**
     * Hanya melepas kolom dan index yang migrasi ini sendiri tambahkan.
     */
    public function down(): void
    {
        MigrationLedger::dropIndexIfCreated(self::KEY, 'personal_access_tokens', 'personal_access_tokens_expires_at_index');
        MigrationLedger::dropIndexIfCreated(self::KEY, 'reservations', 'reservations_payment_status_index');
        MigrationLedger::dropIndexIfCreated(self::KEY, 'reservations', 'reservations_status_index');
        MigrationLedger::dropIndexIfCreated(self::KEY, 'reservations', 'reservations_booking_date_index');
        MigrationLedger::dropColumnIfCreated(self::KEY, 'users', 'remember_token');
        MigrationLedger::dropColumnIfCreated(self::KEY, 'users', 'email_verified_at');
    }
};
