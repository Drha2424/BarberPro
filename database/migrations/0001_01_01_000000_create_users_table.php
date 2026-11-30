<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    private const KEY = '0001_01_01_000000_create_users_table';

    /**
     * Run the migrations.
     *
     * Setiap tabel dijaga sendiri: users dan password_reset_tokens bisa sudah
     * ada sementara sessions belum.
     */
    public function up(): void
    {
        MigrationLedger::createTableIfMissing(self::KEY, 'users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone', 20)->nullable();
            $table->string('role', 20)->default('customer');
            $table->rememberToken();
            $table->timestamps();
        });

        MigrationLedger::createTableIfMissing(self::KEY, 'password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        MigrationLedger::createTableIfMissing(self::KEY, 'sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Hanya menjatuhkan tabel yang migrasi ini sendiri buat.
     */
    public function down(): void
    {
        MigrationLedger::dropTableIfCreated(self::KEY, 'sessions');
        MigrationLedger::dropTableIfCreated(self::KEY, 'password_reset_tokens');
        MigrationLedger::dropTableIfCreated(self::KEY, 'users');
        MigrationLedger::dropLedgerIfEmpty();
    }
};
