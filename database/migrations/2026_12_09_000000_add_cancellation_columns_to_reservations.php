<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const KEY = '2026_12_09_000000_add_cancellation_columns_to_reservations';

    /**
     * Aditif saja: dua kolom nullable untuk pembatalan oleh pelanggan.
     * Tidak mengubah tipe, nullability, atau panjang kolom yang sudah ada.
     * Tidak ada tabel baru, jadi tidak perlu RLS tambahan (reservations sudah RLS).
     */
    public function up(): void
    {
        MigrationLedger::addColumnIfMissing(self::KEY, 'reservations', 'cancellation_reason', function (Blueprint $table) {
            $table->string('cancellation_reason', 255)->nullable();
        });

        MigrationLedger::addColumnIfMissing(self::KEY, 'reservations', 'cancelled_at', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    /**
     * Hanya melepas kolom yang migrasi ini sendiri tambahkan.
     */
    public function down(): void
    {
        MigrationLedger::dropColumnIfCreated(self::KEY, 'reservations', 'cancelled_at');
        MigrationLedger::dropColumnIfCreated(self::KEY, 'reservations', 'cancellation_reason');
    }
};
