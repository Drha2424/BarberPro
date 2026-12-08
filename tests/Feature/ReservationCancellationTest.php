<?php

namespace Tests\Feature;

use App\Mail\PaymentReceivedMail;
use App\Mail\ReservationCancelledMail;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\TimeSlot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

class ReservationCancellationTest extends TestCase
{
    use BuildsPayments, RefreshDatabase;

    private const WEBHOOK = '/api/payments/midtrans/notification';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->setUpPaymentFixtures();
    }

    private function cancelUrl(Reservation $reservation): string
    {
        return '/api/my-reservations/'.$reservation->id.'/cancel';
    }

    private function base(string $path): string
    {
        return 'https://api.sandbox.midtrans.com'.$path;
    }

    /**
     * @return array<string, mixed>
     */
    private function midtransCancelOk(Payment $payment): array
    {
        return [
            'status_code' => '200',
            'status_message' => 'Success, transaction is canceled',
            'transaction_id' => $payment->transaction_id,
            'order_id' => $payment->order_id,
            'payment_type' => 'qris',
            'transaction_status' => 'cancel',
            'gross_amount' => '50000.00',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function midtrans412(): array
    {
        return [
            'status_code' => '412',
            'status_message' => 'Merchant cannot modify the status of the transaction',
        ];
    }

    public function test_owner_cancels_unpaid_cash_reservation_with_reason(): void
    {
        Http::fake();
        $reservation = $this->reservation(['payment_method' => 'CASH']);

        Sanctum::actingAs($this->customer);

        $this->postJson($this->cancelUrl($reservation), ['reason' => '  Ada keperluan mendadak  '])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reservation.status', 'Cancelled')
            ->assertJsonPath('data.reservation.payment_status', 'Pending')
            ->assertJsonPath('data.reservation.cancellation_reason', 'Ada keperluan mendadak')
            ->assertJsonPath('data.payment', null)
            ->assertJsonPath('data.payment_cancellation', 'none');

        $reservation->refresh();
        $this->assertSame('Cancelled', $reservation->status);
        $this->assertSame('Ada keperluan mendadak', $reservation->cancellation_reason);
        $this->assertNotNull($reservation->cancelled_at);

        Http::assertNothingSent();
        Mail::assertQueued(ReservationCancelledMail::class, 1);
        Mail::assertQueued(ReservationCancelledMail::class, fn (ReservationCancelledMail $mail) => $mail->hasTo($this->customer->email));
    }

    public function test_reason_is_optional_and_validated(): void
    {
        Http::fake();
        Sanctum::actingAs($this->customer);

        $withoutReason = $this->reservation();
        $this->postJson($this->cancelUrl($withoutReason))
            ->assertOk()
            ->assertJsonPath('data.reservation.cancellation_reason', null);

        $tooLong = $this->reservation();
        $this->postJson($this->cancelUrl($tooLong), ['reason' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
        $this->assertSame('Pending', $tooLong->fresh()->status);

        $notString = $this->reservation();
        $this->postJson($this->cancelUrl($notString), ['reason' => ['x']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
        $this->assertSame('Pending', $notString->fresh()->status);
    }

    public function test_guest_gets_401_and_other_customer_gets_404_without_changes(): void
    {
        Http::fake();
        $reservation = $this->reservation();

        $this->postJson($this->cancelUrl($reservation))->assertUnauthorized();

        Sanctum::actingAs($this->otherCustomer);
        $this->postJson($this->cancelUrl($reservation))
            ->assertNotFound()
            ->assertJsonPath('message', 'Reservasi tidak ditemukan.');

        // Admin juga tidak lewat endpoint pelanggan ini untuk reservasi yang bukan miliknya.
        Sanctum::actingAs($this->admin);
        $this->postJson($this->cancelUrl($reservation))->assertNotFound();

        $this->assertSame('Pending', $reservation->fresh()->status);
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_unknown_reservation_returns_404(): void
    {
        Sanctum::actingAs($this->customer);

        $this->postJson('/api/my-reservations/'.fake()->uuid().'/cancel')->assertNotFound();
    }

    public function test_paid_reservation_cannot_be_cancelled_by_customer(): void
    {
        Http::fake();
        $reservation = $this->reservation(['status' => 'Confirmed', 'payment_status' => 'Paid']);

        Sanctum::actingAs($this->customer);

        $response = $this->postJson($this->cancelUrl($reservation))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reservation']);

        $this->assertStringContainsString('Hubungi admin', $response->json('errors.reservation.0'));
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'Confirmed', 'payment_status' => 'Paid']);
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_completed_cancelled_and_refunded_reservations_are_rejected(): void
    {
        Http::fake();
        Sanctum::actingAs($this->customer);

        foreach ([
            ['status' => 'Completed', 'payment_status' => 'Paid'],
            ['status' => 'Completed', 'payment_status' => 'Pending'],
            ['status' => 'Cancelled', 'payment_status' => 'Pending'],
            ['status' => 'Confirmed', 'payment_status' => 'Refunded'],
            ['status' => 'Pending', 'payment_status' => 'Refunded'],
        ] as $state) {
            $reservation = $this->reservation($state);

            $this->postJson($this->cancelUrl($reservation))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['reservation']);

            $this->assertDatabaseHas('reservations', ['id' => $reservation->id, ...$state]);
        }

        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_cancelling_twice_second_time_is_422(): void
    {
        Http::fake();
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);

        $this->postJson($this->cancelUrl($reservation))->assertOk();
        $this->postJson($this->cancelUrl($reservation))
            ->assertUnprocessable()
            ->assertJsonPath('errors.reservation.0', 'Reservasi ini sudah dibatalkan.');

        Mail::assertQueued(ReservationCancelledMail::class, 1);
    }

    public function test_pending_qris_is_cancelled_at_midtrans_and_recorded(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        Http::fake([
            $this->base('/v2/'.$payment->order_id.'/cancel') => Http::response($this->midtransCancelOk($payment)),
        ]);

        Sanctum::actingAs($this->customer);

        $this->postJson($this->cancelUrl($reservation), ['reason' => 'Batal'])
            ->assertOk()
            ->assertJsonPath('data.payment_cancellation', 'cancelled')
            ->assertJsonPath('data.payment.transaction_status', 'cancel')
            ->assertJsonPath('data.reservation.status', 'Cancelled');

        Http::assertSent(fn (Request $request) => $request->url() === $this->base('/v2/'.$payment->order_id.'/cancel')
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode($this->serverKey().':')));
        Http::assertSentCount(1);

        $this->assertSame('cancel', $payment->fresh()->transaction_status);
        $this->assertSame('Pending', $reservation->fresh()->payment_status);
        Mail::assertQueued(ReservationCancelledMail::class, 1);
    }

    public function test_midtrans_unreachable_still_cancels_booking_and_marks_cancel_requested(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        Http::fake([
            $this->base('/v2/'.$payment->order_id.'/cancel') => Http::failedConnection(),
            $this->base('/v2/'.$payment->order_id.'/status') => Http::failedConnection(),
        ]);

        Sanctum::actingAs($this->customer);

        $this->postJson($this->cancelUrl($reservation))
            ->assertOk()
            ->assertJsonPath('data.payment_cancellation', 'cancel_requested')
            ->assertJsonPath('data.payment.transaction_status', 'cancel_requested')
            ->assertJsonPath('data.reservation.status', 'Cancelled');

        $this->assertSame('cancel_requested', $payment->fresh()->transaction_status);
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'Cancelled', 'payment_status' => 'Pending']);
        Mail::assertQueued(ReservationCancelledMail::class, 1);
    }

    public function test_cancel_rejected_but_midtrans_still_pending_marks_cancel_requested(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        Http::fake([
            $this->base('/v2/'.$payment->order_id.'/cancel') => Http::response($this->midtrans412()),
            $this->base('/v2/'.$payment->order_id.'/status') => Http::response($this->notification($payment, 'pending')),
        ]);

        Sanctum::actingAs($this->customer);

        $this->postJson($this->cancelUrl($reservation))
            ->assertOk()
            ->assertJsonPath('data.payment_cancellation', 'cancel_requested');

        $this->assertSame('cancel_requested', $payment->fresh()->transaction_status);
        $this->assertSame('Cancelled', $reservation->fresh()->status);
    }

    public function test_cancel_rejected_because_already_settled_does_not_cancel_and_applies_paid(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        Http::fake([
            $this->base('/v2/'.$payment->order_id.'/cancel') => Http::response($this->midtrans412()),
            $this->base('/v2/'.$payment->order_id.'/status') => Http::response($this->notification($payment, 'settlement')),
        ]);

        Sanctum::actingAs($this->customer);

        $this->postJson($this->cancelUrl($reservation), ['reason' => 'Batal'])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.reservation.status', 'Confirmed')
            ->assertJsonPath('data.reservation.payment_status', 'Paid')
            ->assertJsonPath('data.payment.transaction_status', 'settlement')
            ->assertJsonPath('data.payment.is_paid', true);

        $reservation->refresh();
        $this->assertSame('Paid', $reservation->payment_status);
        $this->assertSame('Confirmed', $reservation->status);
        $this->assertNull($reservation->cancelled_at);
        $this->assertNull($reservation->cancellation_reason);
        $this->assertNotNull($payment->fresh()->paid_at);

        Mail::assertNotQueued(ReservationCancelledMail::class);
        Mail::assertQueued(PaymentReceivedMail::class, 1);
    }

    public function test_cancel_rejected_because_already_expired_cancels_booking_with_expire_recorded(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        Http::fake([
            $this->base('/v2/'.$payment->order_id.'/cancel') => Http::response($this->midtrans412()),
            $this->base('/v2/'.$payment->order_id.'/status') => Http::response($this->notification($payment, 'expire')),
        ]);

        Sanctum::actingAs($this->customer);

        $this->postJson($this->cancelUrl($reservation))
            ->assertOk()
            ->assertJsonPath('data.payment_cancellation', 'cancelled')
            ->assertJsonPath('data.payment.transaction_status', 'expire');

        $this->assertSame('expire', $payment->fresh()->transaction_status);
        $this->assertSame('Cancelled', $reservation->fresh()->status);
    }

    public function test_settlement_after_cancel_goes_to_needs_review_and_never_becomes_paid(): void
    {
        foreach (['cancel', 'cancel_requested'] as $paymentState) {
            $reservation = $this->reservation();
            $payment = $this->pendingPayment($reservation);
            Http::fake([
                $this->base('/v2/'.$payment->order_id.'/cancel') => $paymentState === 'cancel'
                    ? Http::response($this->midtransCancelOk($payment))
                    : Http::failedConnection(),
                $this->base('/v2/'.$payment->order_id.'/status') => Http::failedConnection(),
            ]);

            Sanctum::actingAs($this->customer);
            $this->postJson($this->cancelUrl($reservation))->assertOk();
            $this->assertSame($paymentState, $payment->fresh()->transaction_status);

            $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement'))
                ->assertOk()
                ->assertJsonPath('result', 'needs_review');

            $reservation->refresh();
            $this->assertSame('Cancelled', $reservation->status);
            $this->assertSame('Pending', $reservation->payment_status);
            // Dana tercatat di payment untuk ditindaklanjuti admin (refund manual).
            $this->assertNotNull($payment->fresh()->paid_at);
            $this->assertSame('settlement', $payment->fresh()->transaction_status);

            // Duplikat tetap 200 dan tidak mengubah apa pun.
            $this->postJson(self::WEBHOOK, $this->notification($payment, 'settlement'))
                ->assertOk()
                ->assertJsonPath('result', 'duplicate');
            $this->assertSame('Pending', $reservation->fresh()->payment_status);
        }

        Mail::assertNotQueued(PaymentReceivedMail::class);
    }

    public function test_late_pending_notification_does_not_reopen_cancel_requested_payment(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        Http::fake([
            $this->base('/v2/'.$payment->order_id.'/cancel') => Http::failedConnection(),
            $this->base('/v2/'.$payment->order_id.'/status') => Http::failedConnection(),
        ]);

        Sanctum::actingAs($this->customer);
        $this->postJson($this->cancelUrl($reservation))->assertOk();

        $this->postJson(self::WEBHOOK, $this->notification($payment, 'pending'))
            ->assertOk()
            ->assertJsonPath('result', 'ignored');
        $this->assertSame('cancel_requested', $payment->fresh()->transaction_status);

        // Notifikasi cancel/expire dari Midtrans menutup payment dengan status resmi.
        $this->postJson(self::WEBHOOK, $this->notification($payment, 'cancel'))->assertOk();
        $this->assertSame('cancel', $payment->fresh()->transaction_status);
    }

    public function test_refresh_never_turns_a_cancelled_reservation_into_paid(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        Http::fake([
            $this->base('/v2/'.$payment->order_id.'/status') => Http::response($this->notification($payment, 'settlement')),
        ]);

        // Dibatalkan admin lewat PUT lama; payment tetap pending (admin tidak menyentuh Midtrans).
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Cancelled'])->assertOk();

        Sanctum::actingAs($this->customer);
        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris?refresh=1')
            ->assertOk()
            ->assertJsonPath('data.reservation.status', 'Cancelled')
            ->assertJsonPath('data.reservation.payment_status', 'Pending');

        $reservation->refresh();
        $this->assertSame('Cancelled', $reservation->status);
        $this->assertSame('Pending', $reservation->payment_status);
        $this->assertNotNull($payment->fresh()->paid_at);
        Mail::assertNotQueued(PaymentReceivedMail::class);
    }

    public function test_cannot_create_new_qris_for_cancelled_reservation(): void
    {
        Http::fake();
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);
        $this->postJson($this->cancelUrl($reservation))->assertOk();

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reservation']);
        Http::assertNothingSent();
    }

    public function test_cancelled_booking_frees_the_slot_for_rebooking(): void
    {
        Http::fake();
        TimeSlot::query()->create(['slot_time' => '10:00:00', 'capacity' => 1, 'is_active' => true]);
        $date = now()->addDay()->toDateString();
        $payload = [
            'service_id' => $this->service->id,
            'booking_date' => $date,
            'booking_time' => '10:00',
            'payment_method' => 'CASH',
        ];

        Sanctum::actingAs($this->customer);
        $first = $this->postJson('/api/reservations', $payload)->assertCreated();

        // Slot penuh untuk pelanggan lain.
        Sanctum::actingAs($this->otherCustomer);
        $this->postJson('/api/reservations', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['booking_time']);
        $this->getJson('/api/slots?date='.$date)->assertJsonPath('data.0.remaining', 0)->assertJsonPath('data.0.available', false);

        // Pelanggan pertama membatalkan: slot terbuka lagi.
        Sanctum::actingAs($this->customer);
        $this->postJson('/api/my-reservations/'.$first->json('data.id').'/cancel')->assertOk();

        $this->getJson('/api/slots?date='.$date)->assertJsonPath('data.0.remaining', 1)->assertJsonPath('data.0.available', true);

        Sanctum::actingAs($this->otherCustomer);
        $this->postJson('/api/reservations', $payload)->assertCreated();
        $this->assertSame(2, Reservation::query()->count());
        $this->assertSame(1, Reservation::query()->active()->count());
    }

    public function test_cancel_does_not_touch_other_reservations_or_payments(): void
    {
        Http::fake();
        $mine = $this->reservation();
        $other = $this->reservation(['user_id' => $this->otherCustomer->id]);
        $otherPayment = $this->pendingPayment($other);

        Sanctum::actingAs($this->customer);
        $this->postJson($this->cancelUrl($mine))->assertOk();

        $this->assertSame('Pending', $other->fresh()->status);
        $this->assertSame('pending', $otherPayment->fresh()->transaction_status);
    }
}
