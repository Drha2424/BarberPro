<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const KEY = '0001_01_01_000004_create_services_table';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        MigrationLedger::createTableIfMissing(self::KEY, 'services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2);
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('icon', 50)->nullable();
            $table->string('badge', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        MigrationLedger::dropTableIfCreated(self::KEY, 'services');
    }
};
