<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminReservationUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Service $service;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->customer = User::factory()->create();
        $this->service = Service::query()->create([
            'name' => 'Signature Cut',
            'price' => 45000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);
    }

    public function test_confirming_payment_does_not_complete_the_reservation(): void
    {
        $reservation = $this->reservation([
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/reservations/'.$reservation->id, [
            'payment_status' => 'Paid',
        ])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'Paid')
            ->assertJsonPath('data.status', 'Confirmed');

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'payment_status' => 'Paid',
            'status' => 'Confirmed',
        ]);
    }

    public function test_reservation_can_be_completed_after_payment_is_paid(): void
    {
        $reservation = $this->reservation([
            'status' => 'Confirmed',
            'payment_status' => 'Paid',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/reservations/'.$reservation->id, [
            'status' => 'Completed',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'Completed')
            ->assertJsonPath('data.payment_status', 'Paid');

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'status' => 'Completed',
            'payment_status' => 'Paid',
        ]);
    }

    public function test_completing_before_payment_is_paid_returns_422(): void
    {
        $reservation = $this->reservation([
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ]);

        Sanctum::actingAs($this->admin);

        $response = $this->putJson('/api/admin/reservations/'.$reservation->id, [
            'status' => 'Completed',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['status']);
        $this->assertSame(
            'Reservasi hanya bisa diselesaikan setelah pembayaran berstatus Paid.',
            $response->json('errors.status.0')
        );

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ]);
    }

    public function test_confirm_and_complete_cannot_be_sent_together(): void
    {
        $reservation = $this->reservation([
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/reservations/'.$reservation->id, [
            'payment_status' => 'Paid',
            'status' => 'Completed',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ]);
    }

    public function test_cancelled_reservation_cannot_confirm_payment(): void
    {
        $reservation = $this->reservation([
            'status' => 'Cancelled',
            'payment_status' => 'Pending',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/reservations/'.$reservation->id, [
            'payment_status' => 'Paid',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_status']);

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'status' => 'Cancelled',
            'payment_status' => 'Pending',
        ]);
    }

    public function test_display_labels_are_not_status_values(): void
    {
        $reservation = $this->reservation();

        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/reservations/'.$reservation->id, [
            'status' => 'Selesai',
            'payment_status' => 'Belum dibayar',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'payment_status']);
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
            'customer_name' => 'Nita Wijaya',
            'customer_phone' => '081234567890',
            'service_id' => $this->service->id,
            'booking_date' => '2025-10-15',
            'booking_time' => '10:00:00',
            'notes' => null,
            'payment_method' => 'CASH',
            'total_price' => 45000,
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ], $overrides));
    }
}
