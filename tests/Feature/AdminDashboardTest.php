<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Service $cut;

    private Service $color;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->customer = User::factory()->create();
        $this->cut = Service::query()->create([
            'name' => 'Signature Cut',
            'price' => 45000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);
        $this->color = Service::query()->create([
            'name' => 'Coloring Pastel',
            'price' => 60000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);
    }

    public function test_guest_cannot_view_the_dashboard(): void
    {
        $this->getJson('/api/admin/dashboard')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_non_admin_cannot_view_the_dashboard(): void
    {
        Sanctum::actingAs($this->customer);

        $this->getJson('/api/admin/dashboard')
            ->assertForbidden()
            ->assertExactJson([
                'success' => false,
                'message' => 'Akses ditolak.',
            ]);
    }

    public function test_admin_dashboard_returns_all_time_aggregates_and_todays_reservations(): void
    {
        // 04:00 UTC = 12:00 WITA, tanggal kalender sama di kedua zona.
        $this->travelTo(Carbon::parse('2025-10-15 04:00:00', 'UTC'));

        $nita = $this->reservation([
            'customer_name' => 'Nita Wijaya',
            'service_id' => $this->cut->id,
            'booking_date' => '2025-10-15',
            'booking_time' => '10:00:00',
            'total_price' => 100000,
            'payment_status' => 'Paid',
            'status' => 'Completed',
        ]);
        $siska = $this->reservation([
            'customer_name' => 'Siska Kohl',
            'service_id' => $this->color->id,
            'booking_date' => '2025-10-15',
            'booking_time' => '13:00:00',
            'total_price' => 50000,
            'payment_status' => 'Pending',
            'status' => 'Pending',
        ]);
        $this->reservation([
            'customer_name' => 'Sudah bayar belum selesai',
            'booking_date' => '2025-10-10',
            'booking_time' => '09:00:00',
            'total_price' => 200000,
            'payment_status' => 'Paid',
            'status' => 'Confirmed',
        ]);
        $this->reservation([
            'customer_name' => 'Refund',
            'booking_date' => '2025-10-10',
            'total_price' => 80000,
            'payment_status' => 'Refunded',
            'status' => 'Completed',
        ]);
        $this->reservation([
            'customer_name' => 'Batal tapi sempat Paid',
            'booking_date' => '2025-10-11',
            'total_price' => 90000,
            'payment_status' => 'Paid',
            'status' => 'Cancelled',
        ]);
        $this->reservation([
            'customer_name' => 'Batal belum bayar',
            'booking_date' => '2025-10-12',
            'total_price' => 10000,
            'payment_status' => 'Pending',
            'status' => 'Cancelled',
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => [
                    'total_reservations' => 6,
                    'total_sales' => 300000,
                    'today' => [
                        'count' => 2,
                        'date' => '2025-10-15',
                        'reservations' => [
                            [
                                'id' => $nita->id,
                                'customer_name' => 'Nita Wijaya',
                                'booking_date' => '2025-10-15',
                                'booking_time' => '10:00:00',
                                'service' => [
                                    'id' => $this->cut->id,
                                    'name' => 'Signature Cut',
                                ],
                                'payment_status' => 'Paid',
                                'status' => 'Completed',
                            ],
                            [
                                'id' => $siska->id,
                                'customer_name' => 'Siska Kohl',
                                'booking_date' => '2025-10-15',
                                'booking_time' => '13:00:00',
                                'service' => [
                                    'id' => $this->color->id,
                                    'name' => 'Coloring Pastel',
                                ],
                                'payment_status' => 'Pending',
                                'status' => 'Pending',
                            ],
                        ],
                    ],
                ],
            ]);
    }

    public function test_today_uses_asia_makassar_when_utc_is_still_the_previous_day(): void
    {
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        // 16:30 UTC = 00:30 hari berikutnya di WITA (UTC+8).
        $this->travelTo(Carbon::parse('2025-10-15 16:30:00', 'UTC'));

        $afterMidnight = $this->reservation([
            'customer_name' => 'Nita Wijaya',
            'booking_date' => '2025-10-16',
            'booking_time' => '00:30:00',
            'total_price' => 150000,
            'payment_status' => 'Paid',
            'status' => 'Confirmed',
        ]);
        $this->reservation([
            'customer_name' => 'Masih kemarin di WITA',
            'booking_date' => '2025-10-15',
            'booking_time' => '23:30:00',
            'total_price' => 50000,
            'payment_status' => 'Paid',
            'status' => 'Completed',
        ]);

        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/admin/dashboard');

        $response->assertOk();
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('2025-10-16', $response->json('data.today.date'));
        $this->assertSame(1, $response->json('data.today.count'));
        $this->assertSame($afterMidnight->id, $response->json('data.today.reservations.0.id'));
        $this->assertSame('00:30:00', $response->json('data.today.reservations.0.booking_time'));
        $this->assertSame(200000, $response->json('data.total_sales'));
        $this->assertSame(2, $response->json('data.total_reservations'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function reservation(array $overrides = []): Reservation
    {
        $this->sequence++;

        return Reservation::query()->create(array_merge([
            'user_id' => $this->customer->id,
            'booking_code' => sprintf('BP-%06d', $this->sequence),
            'customer_name' => 'Pelanggan',
            'customer_phone' => '081234567890',
            'service_id' => $this->cut->id,
            'booking_date' => '2025-10-15',
            'booking_time' => '10:00:00',
            'notes' => null,
            'payment_method' => 'CASH',
            'total_price' => 100000,
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ], $overrides));
    }
}
