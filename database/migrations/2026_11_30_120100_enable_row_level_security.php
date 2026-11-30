<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Tabel baru (sessions, cache, jobs, migrations, dan buku catatan migrasi)
     * tidak otomatis kebagian RLS. Di Supabase, Data API anon ditolak hanya
     * jika RLS menyala dan tidak ada policy. Peran postgres yang dipakai
     * Laravel melewati RLS selama tidak FORCE, jadi aplikasi tetap bisa menulis.
     *
     * Juga menyalakan RLS pada tabel public lain yang belum menyala. Di database
     * yang sudah hidup, enam tabel lama sudah RLS sehingga langkah ini no-op
     * untuk mereka.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $tables = DB::select(
            "select c.relname as name
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema()
               and c.relkind = 'r'
               and c.relrowsecurity = false"
        );

        foreach ($tables as $table) {
            $name = '"'.str_replace('"', '""', $table->name).'"';
            DB::statement("ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY");
        }
    }

    /**
     * Sengaja kosong. Jangan DISABLE ROW LEVEL SECURITY: tabel yang tetap ada
     * harus terus menolak kunci anon Data API.
     */
    public function down(): void
    {
        //
    }
};
