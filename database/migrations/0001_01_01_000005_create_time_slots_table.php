<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const KEY = '0001_01_01_000005_create_time_slots_table';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        MigrationLedger::createTableIfMissing(self::KEY, 'time_slots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->time('slot_time')->unique();
            $table->unsignedTinyInteger('capacity');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        MigrationLedger::dropTableIfCreated(self::KEY, 'time_slots');
    }
};
