<?php

namespace App\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mencatat tabel, kolom, dan index yang benar-benar dibuat sebuah migrasi.
 *
 * Database Supabase sudah punya tabel bisnis tanpa tabel `migrations`.
 * `migrate` tetap mencatat file create sebagai sudah jalan. `down()` hanya
 * membatalkan objek yang migrasi ini sendiri buat, supaya `migrate:rollback`
 * tidak menjatuhkan tabel yang sudah ada beserta datanya.
 */
class MigrationLedger
{
    public const TABLE = 'migration_created_objects';

    public static function createTableIfMissing(string $migration, string $table, Closure $callback): void
    {
        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, $callback);
        self::mark($migration, 'table', $table);
    }

    public static function addColumnIfMissing(string $migration, string $table, string $column, Closure $callback): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, $callback);
        self::mark($migration, 'column', $table.'.'.$column);
    }

    /**
     * @param  string|list<string>  $columns
     */
    public static function addIndexIfMissing(string $migration, string $table, string|array $columns, string $indexName): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $columnList = array_values((array) $columns);

        if (Schema::hasIndex($table, $indexName) || Schema::hasIndex($table, $columnList)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $indexName) {
            $blueprint->index($columns, $indexName);
        });

        self::mark($migration, 'index', $indexName);
    }

    public static function dropTableIfCreated(string $migration, string $table): void
    {
        if (! self::wasCreated($migration, 'table', $table)) {
            return;
        }

        Schema::dropIfExists($table);
        self::forget($migration, 'table', $table);
    }

    public static function dropColumnIfCreated(string $migration, string $table, string $column): void
    {
        $name = $table.'.'.$column;

        if (! self::wasCreated($migration, 'column', $name)) {
            return;
        }

        if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
            Schema::table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->dropColumn($column);
            });
        }

        self::forget($migration, 'column', $name);
    }

    public static function dropIndexIfCreated(string $migration, string $table, string $indexName): void
    {
        if (! self::wasCreated($migration, 'index', $indexName)) {
            return;
        }

        if (Schema::hasTable($table) && Schema::hasIndex($table, $indexName)) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexName) {
                $blueprint->dropIndex($indexName);
            });
        }

        self::forget($migration, 'index', $indexName);
    }

    public static function dropLedgerIfEmpty(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (DB::table(self::TABLE)->count() === 0) {
            Schema::dropIfExists(self::TABLE);
        }
    }

    private static function mark(string $migration, string $type, string $name): void
    {
        self::ensure();

        DB::table(self::TABLE)->insertOrIgnore([
            'migration' => $migration,
            'object_type' => $type,
            'object_name' => $name,
        ]);
    }

    private static function wasCreated(string $migration, string $type, string $name): bool
    {
        if (! Schema::hasTable(self::TABLE)) {
            return false;
        }

        return DB::table(self::TABLE)
            ->where('migration', $migration)
            ->where('object_type', $type)
            ->where('object_name', $name)
            ->exists();
    }

    private static function forget(string $migration, string $type, string $name): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        DB::table(self::TABLE)
            ->where('migration', $migration)
            ->where('object_type', $type)
            ->where('object_name', $name)
            ->delete();
    }

    private static function ensure(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->string('migration');
            $table->string('object_type');
            $table->string('object_name');
            $table->primary(['migration', 'object_type', 'object_name']);
        });
    }
}
