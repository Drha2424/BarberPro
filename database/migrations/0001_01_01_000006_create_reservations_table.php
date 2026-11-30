<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const KEY = '0001_01_01_000006_create_reservations_table';

    /**
     * Run the migrations.
     *
     * user_id dan payment_method boleh null, sama seperti data yang sudah ada.
     * Panjang booking_code, status, dan payment_status tidak diperkecil.
     */
    public function up(): void
    {
        MigrationLedger::createTableIfMissing(self::KEY, 'reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('booking_code', 50)->unique();
            $table->string('customer_name');
            $table->string('customer_phone', 20);
            $table->foreignUuid('service_id')->nullable()->constrained('services')->restrictOnDelete();
            $table->date('booking_date');
            $table->time('booking_time');
            $table->string('notes', 255)->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->decimal('total_price', 12, 2);
            $table->string('status', 50)->nullable()->default('Pending');
            $table->string('payment_status', 50)->nullable()->default('Pending');
            $table->timestamps();

            $table->index('booking_date', 'reservations_booking_date_index');
            $table->index('status', 'reservations_status_index');
            $table->index('payment_status', 'reservations_payment_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        MigrationLedger::dropTableIfCreated(self::KEY, 'reservations');
    }
};
