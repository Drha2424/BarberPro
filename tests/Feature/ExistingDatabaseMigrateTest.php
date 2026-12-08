<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExistingDatabaseMigrateTest extends TestCase
{
    private ?string $sqlitePath = null;

    private const USER_ID = '11111111-1111-4111-8111-111111111111';

    private const SERVICE_ID = '22222222-2222-4222-8222-222222222222';

    private const SLOT_ID = '33333333-3333-4333-8333-333333333333';

    private const RESERVATION_ID = '44444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') === 'sqlite') {
            $this->sqlitePath = sys_get_temp_dir().'/barberpro-existing-'.bin2hex(random_bytes(4)).'.sqlite';
            touch($this->sqlitePath);
            config(['database.connections.sqlite.database' => $this->sqlitePath]);
            DB::purge('sqlite');
            DB::reconnect('sqlite');
        }
    }

    protected function tearDown(): void
    {
        DB::disconnect();

        // Test ini menjatuhkan/me-rollback skema. Paksa RefreshDatabase pada
        // test berikutnya (misalnya di Postgres lokal) untuk migrate ulang.
        RefreshDatabaseState::$migrated = false;

        if ($this->sqlitePath !== null && is_file($this->sqlitePath)) {
            unlink($this->sqlitePath);
        }

        parent::tearDown();
    }

    public function test_migrate_onto_preexisting_tables_is_idempotent_and_rollback_keeps_rows(): void
    {
        $this->installLegacySchema();
        $this->insertLegacyRows();

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertStringContainsString('Nothing to migrate', Artisan::output());

        $this->assertTrue(Schema::hasTable('sessions'));
        $this->assertTrue(Schema::hasTable('cache'));
        $this->assertTrue(Schema::hasTable('cache_locks'));
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('job_batches'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
        $this->assertTrue(Schema::hasTable('payments'));
        $this->assertTrue(Schema::hasColumn('payments', 'order_id'));
        $this->assertTrue(Schema::hasColumn('reservations', 'cancellation_reason'));
        $this->assertTrue(Schema::hasColumn('reservations', 'cancelled_at'));
        $this->assertTrue(Schema::hasColumn('users', 'email_verified_at'));
        $this->assertTrue(Schema::hasColumn('users', 'remember_token'));
        $this->assertTrue(Schema::hasIndex('reservations', 'reservations_booking_date_index'));
        $this->assertTrue(Schema::hasIndex('reservations', 'reservations_status_index'));
        $this->assertTrue(Schema::hasIndex('reservations', 'reservations_payment_status_index'));
        $this->assertTrue(Schema::hasIndex('personal_access_tokens', 'personal_access_tokens_expires_at_index'));
        $this->assertTrue(Schema::hasIndex('reservations', 'reservations_user_id_idx'));

        $this->assertSame('Pemilik Lama', DB::table('users')->where('id', self::USER_ID)->value('name'));
        $this->assertNull(DB::table('reservations')->where('id', self::RESERVATION_ID)->value('user_id'));
        $this->assertNull(DB::table('reservations')->where('id', self::RESERVATION_ID)->value('payment_method'));
        $this->assertSame(1, DB::table('services')->count());
        $this->assertSame(1, DB::table('time_slots')->count());
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame(1, DB::table('password_reset_tokens')->count());

        DB::table('reservations')->insert([
            'id' => '55555555-5555-4555-8555-555555555555',
            'booking_code' => 'BP-NULL02',
            'customer_name' => 'Tanpa Akun',
            'customer_phone' => '081200000002',
            'service_id' => self::SERVICE_ID,
            'booking_date' => '2026-10-21',
            'booking_time' => '11:00:00',
            'total_price' => 55000,
            'status' => 'Pending',
            'payment_status' => 'Pending',
            'user_id' => null,
            'payment_method' => null,
            'created_at' => now(),
        ]);

        if (DB::getDriverName() === 'pgsql') {
            $this->assertPostgresShapeUnchanged();
            $this->assertRowLevelSecurityWithoutPolicies();
            $this->assertMigrationUserCanWriteSessionAndCache();
            $this->assertPaymentsRowLevelSecurityAndWritable();
        }

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, User::query()->where('email', 'admin@barberpro.test')->count());
        $this->assertSame(1, User::query()->where('email', 'test@example.com')->count());
        $this->assertSame('Pemilik Lama', User::query()->where('email', 'admin@barberpro.test')->value('name'));
        $this->assertSame('customer', User::query()->where('email', 'test@example.com')->value('role'));
        $this->assertSame(2, User::query()->count());

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));

        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('password_reset_tokens'));
        $this->assertTrue(Schema::hasTable('services'));
        $this->assertTrue(Schema::hasTable('time_slots'));
        $this->assertTrue(Schema::hasTable('reservations'));
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
        $this->assertFalse(Schema::hasTable('sessions'));
        $this->assertFalse(Schema::hasTable('cache'));
        $this->assertFalse(Schema::hasTable('jobs'));
        $this->assertFalse(Schema::hasTable('payments'));
        // Kolom pembatalan ditambahkan migrasi ini sendiri, jadi ikut dilepas; baris reservasi lama tetap.
        $this->assertFalse(Schema::hasColumn('reservations', 'cancellation_reason'));
        $this->assertFalse(Schema::hasColumn('reservations', 'cancelled_at'));
        $this->assertFalse(Schema::hasColumn('users', 'email_verified_at'));
        $this->assertFalse(Schema::hasColumn('users', 'remember_token'));
        $this->assertFalse(Schema::hasIndex('reservations', 'reservations_booking_date_index'));
        $this->assertTrue(Schema::hasIndex('reservations', 'reservations_user_id_idx'));

        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame('Pemilik Lama', DB::table('users')->where('id', self::USER_ID)->value('name'));
        $this->assertSame(2, DB::table('reservations')->count());
        $this->assertNull(DB::table('reservations')->where('booking_code', 'BP-KEEP01')->value('payment_method'));
        $this->assertSame(1, DB::table('services')->count());
        $this->assertSame(1, DB::table('time_slots')->count());
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertDatabaseMissing('migrations', [
            'migration' => '0001_01_01_000000_create_users_table',
        ]);

        if (DB::getDriverName() === 'pgsql') {
            $this->assertRowLevelSecurityWithoutPolicies();
        }
    }

    public function test_rollback_drops_tables_this_migration_actually_created(): void
    {
        $this->resetDatabase();

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('reservations'));
        $this->assertTrue(Schema::hasTable('sessions'));
        $this->assertTrue(Schema::hasTable('payments'));

        if (DB::getDriverName() === 'pgsql') {
            $this->assertRowLevelSecurityWithoutPolicies();
            $this->assertMigrationUserCanWriteSessionAndCache();
        }

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));

        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('reservations'));
        $this->assertFalse(Schema::hasTable('sessions'));
        $this->assertFalse(Schema::hasTable('payments'));
        $this->assertFalse(Schema::hasTable('services'));
        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
        $this->assertFalse(Schema::hasTable('migration_created_objects'));
    }

    private function installLegacySchema(): void
    {
        $this->resetDatabase();

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(base_path('tests/Fixtures/legacy_public_schema.sql')));

            return;
        }

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('phone', 20)->nullable();
            $table->string('role', 20)->nullable()->default('customer');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2);
            $table->integer('duration_minutes');
            $table->string('icon', 50)->nullable();
            $table->string('badge', 50)->nullable();
            $table->boolean('is_active')->nullable()->default(true);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('time_slots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->time('slot_time')->unique();
            $table->integer('capacity')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->nullable();
            $table->string('booking_code', 50)->unique();
            $table->string('customer_name');
            $table->string('customer_phone', 20);
            $table->uuid('service_id')->nullable();
            $table->date('booking_date');
            $table->time('booking_time');
            $table->string('notes', 255)->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->decimal('total_price', 12, 2);
            $table->string('status', 50)->nullable()->default('Pending');
            $table->string('payment_status', 50)->nullable()->default('Pending');
            $table->timestamp('created_at')->nullable();
            $table->index('user_id', 'reservations_user_id_idx');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('service_id')->references('id')->on('services')->restrictOnDelete();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('tokenable_type');
            $table->uuid('tokenable_id');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['tokenable_type', 'tokenable_id'], 'personal_access_tokens_tokenable_idx');
        });
    }

    private function insertLegacyRows(): void
    {
        $now = now();

        DB::table('users')->insert([
            'id' => self::USER_ID,
            'name' => 'Pemilik Lama',
            'email' => 'admin@barberpro.test',
            'password' => 'bukan-password-hash',
            'phone' => '081200000000',
            'role' => 'admin',
            'created_at' => $now,
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => 'admin@barberpro.test',
            'token' => 'token-lama',
            'created_at' => $now,
        ]);

        DB::table('services')->insert([
            'id' => self::SERVICE_ID,
            'name' => 'Signature Cut',
            'price' => 45000,
            'duration_minutes' => 45,
            'is_active' => true,
            'description' => null,
            'icon' => 'content_cut',
            'badge' => null,
            'created_at' => $now,
        ]);

        DB::table('time_slots')->insert([
            'id' => self::SLOT_ID,
            'slot_time' => '10:00:00',
            'capacity' => 1,
            'is_active' => true,
            'created_at' => $now,
        ]);

        DB::table('reservations')->insert([
            'id' => self::RESERVATION_ID,
            'booking_code' => 'BP-KEEP01',
            'customer_name' => 'Nita Wijaya',
            'customer_phone' => '081200000001',
            'service_id' => self::SERVICE_ID,
            'booking_date' => '2026-10-20',
            'booking_time' => '10:00:00',
            'total_price' => 45000,
            'status' => 'Pending',
            'payment_status' => 'Pending',
            'user_id' => null,
            'notes' => null,
            'payment_method' => null,
            'created_at' => $now,
        ]);

        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class,
            'tokenable_id' => self::USER_ID,
            'name' => 'auth-token',
            'token' => str_repeat('a', 64),
            'abilities' => '["*"]',
            'last_used_at' => null,
            'expires_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function assertPostgresShapeUnchanged(): void
    {
        $userId = $this->pgsqlColumn('users', 'id');
        $this->assertSame('uuid', $userId->data_type);
        $this->assertSame('NO', $userId->is_nullable);

        $verified = $this->pgsqlColumn('users', 'email_verified_at');
        $this->assertSame('YES', $verified->is_nullable);
        $this->assertStringContainsString('timestamp', $verified->data_type);

        $remember = $this->pgsqlColumn('users', 'remember_token');
        $this->assertSame('YES', $remember->is_nullable);
        $this->assertSame(100, (int) $remember->character_maximum_length);

        $tokenable = $this->pgsqlColumn('personal_access_tokens', 'tokenable_id');
        $this->assertSame('uuid', $tokenable->data_type);
        $tokenId = $this->pgsqlColumn('personal_access_tokens', 'id');
        $this->assertSame('bigint', $tokenId->data_type);

        $userFk = $this->pgsqlColumn('reservations', 'user_id');
        $this->assertSame('uuid', $userFk->data_type);
        $this->assertSame('YES', $userFk->is_nullable);

        $payment = $this->pgsqlColumn('reservations', 'payment_method');
        $this->assertSame('YES', $payment->is_nullable);
        $this->assertSame(20, (int) $payment->character_maximum_length);

        $code = $this->pgsqlColumn('reservations', 'booking_code');
        $this->assertSame(50, (int) $code->character_maximum_length);
        $this->assertSame('NO', $code->is_nullable);

        $status = $this->pgsqlColumn('reservations', 'status');
        $this->assertSame(50, (int) $status->character_maximum_length);
        $this->assertSame('YES', $status->is_nullable);

        $paymentStatus = $this->pgsqlColumn('reservations', 'payment_status');
        $this->assertSame(50, (int) $paymentStatus->character_maximum_length);

        $serviceId = $this->pgsqlColumn('reservations', 'service_id');
        $this->assertSame('YES', $serviceId->is_nullable);

        $deleteRule = DB::selectOne(
            'select rc.delete_rule
             from information_schema.referential_constraints rc
             join information_schema.key_column_usage kcu
               on kcu.constraint_schema = rc.constraint_schema
              and kcu.constraint_name = rc.constraint_name
             where kcu.table_schema = ? and kcu.table_name = ? and kcu.column_name = ?',
            ['public', 'reservations', 'user_id']
        );
        $this->assertSame('SET NULL', $deleteRule->delete_rule);

        $roleCheck = DB::selectOne(
            "select c.conname
             from pg_constraint c
             join pg_class t on t.oid = c.conrelid
             join pg_namespace n on n.oid = t.relnamespace
             where n.nspname = 'public' and t.relname = 'users' and c.contype = 'c'
               and pg_get_constraintdef(c.oid) like '%admin%'"
        );
        $this->assertNotNull($roleCheck);

        $capacityCheck = DB::selectOne(
            "select c.conname
             from pg_constraint c
             join pg_class t on t.oid = c.conrelid
             join pg_namespace n on n.oid = t.relnamespace
             where n.nspname = 'public' and t.relname = 'time_slots' and c.contype = 'c'"
        );
        $this->assertNotNull($capacityCheck);
    }

    private function assertRowLevelSecurityWithoutPolicies(): void
    {
        $tables = DB::select(
            "select c.relname, c.relrowsecurity, c.relforcerowsecurity
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema() and c.relkind = 'r'
             order by c.relname"
        );

        $this->assertNotEmpty($tables);

        foreach ($tables as $table) {
            $this->assertTrue($this->pgBool($table->relrowsecurity), $table->relname);
            $this->assertFalse($this->pgBool($table->relforcerowsecurity), $table->relname);
        }

        $policies = DB::selectOne(
            'select count(*) as total
             from pg_policy p
             join pg_class c on c.oid = p.polrelid
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema()'
        );
        $this->assertSame(0, (int) $policies->total);
    }

    /**
     * payments dibuat setelah migrasi RLS 2026_11_30_120100, jadi harus
     * menyalakan RLS-nya sendiri. Laravel (postgres) tetap bisa menulis.
     */
    private function assertPaymentsRowLevelSecurityAndWritable(): void
    {
        $row = DB::selectOne(
            "select c.relrowsecurity, c.relforcerowsecurity
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema() and c.relname = 'payments'"
        );

        $this->assertNotNull($row);
        $this->assertTrue($this->pgBool($row->relrowsecurity));
        $this->assertFalse($this->pgBool($row->relforcerowsecurity));

        DB::table('payments')->insert([
            'id' => '66666666-6666-4666-8666-666666666666',
            'reservation_id' => self::RESERVATION_ID,
            'order_id' => 'BP-KEEP01-RLSTEST1',
            'gross_amount' => 55000,
            'transaction_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertSame(1, DB::table('payments')->where('order_id', 'BP-KEEP01-RLSTEST1')->count());
        DB::table('payments')->where('order_id', 'BP-KEEP01-RLSTEST1')->delete();
    }

    private function assertMigrationUserCanWriteSessionAndCache(): void
    {
        DB::table('sessions')->insert([
            'id' => 'rls-session',
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'ok',
            'last_activity' => time(),
        ]);
        DB::table('cache')->insert([
            'key' => 'rls-probe',
            'value' => 'ok',
            'expiration' => time() + 60,
        ]);

        $this->assertSame('ok', DB::table('sessions')->where('id', 'rls-session')->value('payload'));
        $this->assertSame('ok', DB::table('cache')->where('key', 'rls-probe')->value('value'));
    }

    private function pgBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function pgsqlColumn(string $table, string $column): object
    {
        $row = DB::selectOne(
            'select data_type, is_nullable, character_maximum_length
             from information_schema.columns
             where table_schema = ? and table_name = ? and column_name = ?',
            ['public', $table, $column]
        );

        $this->assertNotNull($row, "Kolom {$table}.{$column} tidak ada.");

        return $row;
    }

    private function resetDatabase(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP SCHEMA IF EXISTS public CASCADE');
            DB::statement('CREATE SCHEMA public');

            return;
        }

        Schema::dropAllTables();
    }
}
