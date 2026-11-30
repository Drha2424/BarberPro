<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const KEY = '0001_01_01_000001_create_cache_table';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        MigrationLedger::createTableIfMissing(self::KEY, 'cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        MigrationLedger::createTableIfMissing(self::KEY, 'cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        MigrationLedger::dropTableIfCreated(self::KEY, 'cache');
        MigrationLedger::dropTableIfCreated(self::KEY, 'cache_locks');
    }
};
