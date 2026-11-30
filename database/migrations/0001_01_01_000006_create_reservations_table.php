<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->string('booking_code', 32)->unique();
            $table->string('customer_name');
            $table->string('customer_phone', 20);
            $table->foreignUuid('service_id')->constrained('services');
            $table->date('booking_date');
            $table->time('booking_time');
            $table->string('notes', 255)->nullable();
            $table->string('payment_method', 20);
            $table->decimal('total_price', 12, 2);
            $table->string('status', 20)->default('Pending');
            $table->string('payment_status', 20)->default('Pending');
            $table->timestamps();

            $table->index('booking_date');
            $table->index('status');
            $table->index('payment_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
