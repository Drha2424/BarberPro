<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Dicek tepat setelah aplikasi dibuat, sebelum RefreshDatabase atau test
     * apa pun membuka koneksi database.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        self::assertNotSupabase($app['config']->get('database'));

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::assertNotSupabase(config('database'));

        // Tidak boleh ada HTTP keluar sungguhan (misalnya ke Midtrans) dari test.
        Http::preventStrayRequests();
    }

    /**
     * Gagalkan test seketika jika koneksi mana pun mengarah ke Supabase.
     *
     * @param  array<string, mixed>  $database
     */
    private static function assertNotSupabase(array $database): void
    {
        foreach (($database['connections'] ?? []) as $name => $connection) {
            foreach (['host', 'url', 'database'] as $key) {
                $value = strtolower((string) ($connection[$key] ?? ''));

                if (str_contains($value, 'supabase')) {
                    throw new RuntimeException(
                        "Test dihentikan: koneksi database '{$name}' ({$key}) mengarah ke Supabase. Test hanya boleh memakai database lokal."
                    );
                }
            }
        }

        $default = $database['default'] ?? null;
        $host = strtolower((string) ($database['connections'][$default]['host'] ?? ''));

        if ($default !== 'sqlite' && ! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('Test dihentikan: koneksi database default bukan lokal.');
        }
    }
}
