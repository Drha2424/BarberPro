<?php

use App\Database\MigrationLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEY = '2026_12_07_120000_create_payments_table';

    /**
     * Tabel baru untuk transaksi Midtrans (QRIS dinamis). Aditif saja:
     * tidak mengubah kolom tabel lama. Satu reservasi bisa punya beberapa
     * percobaan pembayaran (QR kedaluwarsa lalu dibuat ulang), masing-masing
     * dengan order_id unik.
     */
    public function up(): void
    {
        MigrationLedger::createTableIfMissing(self::KEY, 'payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('reservation_id')->constrained('reservations')->restrictOnDelete();
            $table->string('provider', 20)->default('midtrans');
            $table->string('order_id', 50)->unique();
            $table->string('transaction_id', 100)->nullable();
            $table->string('payment_type', 30)->default('qris');
            $table->string('acquirer', 30)->nullable();
            $table->decimal('gross_amount', 12, 2);
            $table->string('currency', 3)->default('IDR');
            $table->string('transaction_status', 30)->default('pending');
            $table->string('fraud_status', 30)->nullable();
            $table->string('status_code', 10)->nullable();
            $table->text('qr_string')->nullable();
            $table->text('qr_url')->nullable();
            $table->timestamp('expiry_time')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('raw_response')->nullable();
            $table->json('last_notification')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();

            $table->index('reservation_id', 'payments_reservation_id_index');
            $table->index('transaction_status', 'payments_transaction_status_index');
        });

        $this->enableRowLevelSecurity();
    }

    /**
     * Hanya menjatuhkan tabel jika migrasi ini sendiri yang membuatnya.
     * RLS tidak dimatikan (tabel yang tetap ada harus terus menolak anon).
     */
    public function down(): void
    {
        MigrationLedger::dropTableIfCreated(self::KEY, 'payments');
    }

    /**
     * Migrasi RLS 2026_11_30_120100 hanya menyentuh tabel yang sudah ada saat
     * itu, jadi payments menyalakan RLS-nya sendiri. Tanpa policy dan tanpa
     * FORCE: anon/authenticated lewat Data API ditolak, sedangkan peran
     * postgres yang dipakai Laravel tetap bisa membaca dan menulis.
     */
    private function enableRowLevelSecurity(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $enabled = DB::selectOne(
            "select c.relrowsecurity as enabled
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema()
               and c.relkind = 'r'
               and c.relname = 'payments'"
        );

        if ($enabled !== null && ! $enabled->enabled) {
            DB::statement('ALTER TABLE "payments" ENABLE ROW LEVEL SECURITY');
        }
    }
};
