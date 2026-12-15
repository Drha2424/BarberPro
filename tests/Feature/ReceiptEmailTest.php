<?php

namespace Tests\Feature;

use App\Mail\PaymentReceivedMail;
use App\Mail\ReservationCancelledMail;
use App\Mail\ReservationCreatedMail;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\TimeSlot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

class ReceiptEmailTest extends TestCase
{
    use BuildsPayments, RefreshDatabase;

    private const WEBHOOK = '/api/payments/midtrans/notification';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->setUpPaymentFixtures();
    }

    private function statusFake(Payment $payment, string $status): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->order_id.'/status' => Http::response($this->notification($payment, $status)),
        ]);
    }

    public function test_cash_booking_sends_one_created_email_to_the_account_email(): void
    {
        TimeSlot::query()->create(['slot_time' => '10:00:00', 'capacity' => 2, 'is_active' => true]);

        Sanctum::actingAs($this->customer);

        $this->postJson('/api/reservations', [
            'service_id' => $this->service->id,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_time' => '10:00',
            'payment_method' => 'CASH',
        ])->assertCreated();

        Mail::assertQueued(ReservationCreatedMail::class, 1);
        Mail::assertQueued(ReservationCreatedMail::class, fn (ReservationCreatedMail $mail) => $mail->hasTo($this->customer->email)
            && $mail->reservation->payment_method === 'CASH');
        Mail::assertNotQueued(PaymentReceivedMail::class);
        Mail::assertNotQueued(ReservationCancelledMail::class);
    }

    public function test_qris_booking_sends_no_created_email(): void
    {
        TimeSlot::query()->create(['slot_time' => '10:00:00', 'capacity' => 2, 'is_active' => true]);

        Sanctum::actingAs($this->customer);

        $this->postJson('/api/reservations', [
            'service_id' => $this->service->id,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_time' => '10:00',
            'payment_method' => 'QRIS',
        ])->assertCreated();

        Mail::assertNotQueued(ReservationCreatedMail::class);
        Mail::assertNotQueued(PaymentReceivedMail::class);
        Mail::assertNotQueued(ReservationCancelledMail::class);
        Mail::assertNothingQueued();
    }

    public function test_qris_booking_then_payment_success_sends_only_the_paid_email_once(): void
    {
        TimeSlot::query()->create(['slot_time' => '10:00:00', 'capacity' => 2, 'is_active' => true]);

        Sanctum::actingAs($this->customer);

        $id = $this->postJson('/api/reservations', [
            'service_id' => $this->service->id,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_time' => '10:00',
            'payment_method' => 'QRIS',
        ])->assertCreated()->json('data.id');

        Mail::assertNothingQueued();

        $reservation = Reservation::query()->findOrFail($id);
        $payment = $this->pendingPayment($reservation);
        $payload = $this->notification($payment, 'settlement');

        $this->postJson(self::WEBHOOK, $payload)->assertOk()->assertJsonPath('result', 'paid');
        $this->postJson(self::WEBHOOK, $payload)->assertOk()->assertJsonPath('result', 'duplicate');

        Mail::assertNotQueued(ReservationCreatedMail::class);
        Mail::assertQueued(PaymentReceivedMail::class, 1);
        Mail::assertQueued(PaymentReceivedMail::class, fn (PaymentReceivedMail $mail) => $mail->hasTo($this->customer->email)
            && $mail->reservation->id === $id);
    }

    public function test_failed_booking_validation_sends_nothing(): void
    {
        Sanctum::actingAs($this->customer);

        $this->postJson('/api/reservations', [
            'service_id' => $this->service->id,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_time' => '10:00',
            'payment_method' => 'QRIS',
        ])->assertUnprocessable();

        Mail::assertNothingQueued();
    }

    public function test_webhook_settlement_sends_paid_receipt_exactly_once_even_with_duplicates(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $payload = $this->notification($payment, 'settlement');

        $this->postJson(self::WEBHOOK, $payload)->assertOk()->assertJsonPath('result', 'paid');
        $this->postJson(self::WEBHOOK, $payload)->assertOk()->assertJsonPath('result', 'duplicate');
        $this->postJson(self::WEBHOOK, $payload)->assertOk()->assertJsonPath('result', 'duplicate');

        Mail::assertQueued(PaymentReceivedMail::class, 1);
        Mail::assertQueued(PaymentReceivedMail::class, fn (PaymentReceivedMail $mail) => $mail->hasTo($this->customer->email)
            && $mail->reservation->id === $reservation->id);
    }

    public function test_refresh_sends_paid_receipt_once_and_later_calls_do_not_resend(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $this->statusFake($payment, 'settlement');

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris?refresh=1')
            ->assertOk()
            ->assertJsonPath('data.reservation.payment_status', 'Paid');
        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris?refresh=1')->assertOk();
        // Webhook menyusul setelah refresh: tidak boleh mengirim ulang.
        $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement'))->assertOk();

        Mail::assertQueued(PaymentReceivedMail::class, 1);
    }

    public function test_admin_manual_confirmation_sends_paid_receipt_once_and_webhook_after_it_does_not_resend(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['payment_status' => 'Paid'])->assertOk();
        // Konfirmasi ulang yang sama tidak mengirim ulang.
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['payment_status' => 'Paid'])->assertOk();

        $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'already_paid');

        Mail::assertQueued(PaymentReceivedMail::class, 1);
    }

    public function test_webhook_then_admin_confirmation_does_not_resend(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement'))->assertOk();

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['payment_status' => 'Paid'])->assertOk();
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Completed'])->assertOk();

        Mail::assertQueued(PaymentReceivedMail::class, 1);
    }

    public function test_no_paid_email_on_failure_paths(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement', ['signature_key' => str_repeat('a', 128)]))->assertForbidden();
        $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement', ['gross_amount' => '1000.00']))->assertStatus(422);
        $this->postJson(self::WEBHOOK, $this->notification($payment, 'expire'))->assertOk();

        $cancelled = $this->reservation();
        $cancelledPayment = $this->pendingPayment($cancelled);
        $cancelled->update(['status' => 'Cancelled']);
        $this->postJson(self::WEBHOOK, $this->notification($cancelledPayment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'needs_review');

        Mail::assertNothingQueued();
    }

    public function test_admin_cancelling_sends_cancelled_email_once_and_other_updates_send_nothing(): void
    {
        $reservation = $this->reservation();

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Confirmed'])->assertOk();
        Mail::assertNothingQueued();

        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Cancelled'])->assertOk();
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Cancelled'])->assertOk();

        Mail::assertQueued(ReservationCancelledMail::class, 1);
        Mail::assertQueued(ReservationCancelledMail::class, fn (ReservationCancelledMail $mail) => $mail->hasTo($this->customer->email));
    }

    public function test_rejected_admin_update_sends_nothing(): void
    {
        $reservation = $this->reservation();

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Completed'])->assertUnprocessable();

        Mail::assertNothingQueued();
    }

    public function test_reservation_without_account_email_is_skipped_without_error(): void
    {
        $reservation = $this->reservation(['user_id' => null]);
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        Mail::assertNothingQueued();
        $this->assertSame('Paid', $reservation->fresh()->payment_status);
    }

    public function test_mailer_failure_never_breaks_booking_payment_or_cancellation(): void
    {
        TimeSlot::query()->create(['slot_time' => '10:00:00', 'capacity' => 5, 'is_active' => true]);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP down'));

        // Booking dibuat walau email gagal.
        Sanctum::actingAs($this->customer);
        $created = $this->postJson('/api/reservations', [
            'service_id' => $this->service->id,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_time' => '10:00',
            'payment_method' => 'CASH',
        ])->assertCreated();
        $this->assertDatabaseHas('reservations', ['id' => $created->json('data.id')]);

        // Pembayaran lewat webhook tetap tercatat dan webhook tetap 200.
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'paid');
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'payment_status' => 'Paid', 'status' => 'Confirmed']);

        // Konfirmasi manual admin dan pembatalan juga tetap sukses.
        $manual = $this->reservation();
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/reservations/'.$manual->id, ['payment_status' => 'Paid'])->assertOk();

        $toCancel = $this->reservation();
        Sanctum::actingAs($this->customer);
        $this->postJson('/api/my-reservations/'.$toCancel->id.'/cancel')->assertOk();
        $this->assertSame('Cancelled', $toCancel->fresh()->status);
    }

    public function test_reservation_model_lookup_is_by_account_not_by_request(): void
    {
        $reservation = $this->reservation();

        $this->assertSame($this->customer->email, Reservation::query()->with('user')->find($reservation->id)->user->email);
    }
}
