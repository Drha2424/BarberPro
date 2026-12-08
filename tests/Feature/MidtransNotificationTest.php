<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

class MidtransNotificationTest extends TestCase
{
    use BuildsPayments, RefreshDatabase;

    private const URL = '/api/payments/midtrans/notification';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPaymentFixtures();
        Http::fake();
    }

    public function test_valid_settlement_marks_reservation_paid_and_confirmed(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::URL, $this->notification($payment, 'settlement', [
            'settlement_time' => '2026-12-07 10:30:44',
        ]))
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'payment_status' => 'Paid',
            'status' => 'Confirmed',
        ]);

        $payment->refresh();
        $this->assertSame('settlement', $payment->transaction_status);
        $this->assertNotNull($payment->paid_at);
        // 10:30:44 WIB = 11:30:44 WITA
        $this->assertSame('2026-12-07T11:30:44+08:00', $payment->paid_at->copy()->setTimezone('Asia/Makassar')->toIso8601String());
        $this->assertSame('settlement', $payment->last_notification['transaction_status']);
        $this->assertNotNull($payment->last_notified_at);
        Http::assertNothingSent();
    }

    public function test_settlement_on_confirmed_reservation_keeps_it_confirmed_and_never_completed(): void
    {
        $reservation = $this->reservation(['status' => 'Confirmed']);
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::URL, $this->notification($payment, 'settlement'))->assertOk();

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'payment_status' => 'Paid',
            'status' => 'Confirmed',
        ]);
    }

    public function test_capture_with_fraud_accept_is_paid_but_fraud_deny_is_not(): void
    {
        $accepted = $this->reservation();
        $acceptedPayment = $this->pendingPayment($accepted);
        $this->postJson(self::URL, $this->notification($acceptedPayment, 'capture'))->assertOk();
        $this->assertSame('Paid', $accepted->fresh()->payment_status);

        $denied = $this->reservation();
        $deniedPayment = $this->pendingPayment($denied);
        $this->postJson(self::URL, $this->notification($deniedPayment, 'capture', ['fraud_status' => 'deny']))->assertOk();
        $this->assertSame('Pending', $denied->fresh()->payment_status);
        $this->assertNull($deniedPayment->fresh()->paid_at);
    }

    public function test_invalid_signature_is_rejected_and_nothing_changes(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::URL, $this->notification($payment, 'settlement', [
            'signature_key' => str_repeat('a', 128),
        ]))->assertForbidden();

        // Signature dihitung dengan server key lain.
        $payload = $this->notification($payment, 'settlement');
        $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'SB-Mid-server-WRONG');
        $this->postJson(self::URL, $payload)->assertForbidden();

        $this->assertSame('Pending', $reservation->fresh()->payment_status);
        $payment->refresh();
        $this->assertSame('pending', $payment->transaction_status);
        $this->assertNull($payment->paid_at);
        $this->assertNull($payment->last_notification);
    }

    public function test_signature_uses_gross_amount_string_exactly_as_sent(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        // Signature dibuat untuk "50000.00", tetapi payload mengirim "50000".
        $payload = $this->notification($payment, 'settlement');
        $payload['gross_amount'] = '50000';

        $this->postJson(self::URL, $payload)->assertForbidden();
        $this->assertSame('Pending', $reservation->fresh()->payment_status);
    }

    public function test_tampered_status_with_old_signature_is_rejected(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        // Signature sah untuk notifikasi pending (status_code 201), lalu status diubah.
        $pending = $this->notification($payment, 'pending');
        $tampered = array_merge($pending, ['transaction_status' => 'settlement', 'status_code' => '200']);

        $this->postJson(self::URL, $tampered)->assertForbidden();
        $this->assertSame('Pending', $reservation->fresh()->payment_status);
    }

    public function test_gross_amount_mismatch_is_rejected_even_with_valid_signature(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::URL, $this->notification($payment, 'settlement', ['gross_amount' => '1000.00']))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Nominal tidak cocok dengan transaksi.');

        $this->assertSame('Pending', $reservation->fresh()->payment_status);
        $this->assertSame('pending', $payment->fresh()->transaction_status);
        $this->assertNull($payment->fresh()->paid_at);
    }

    public function test_transaction_id_mismatch_is_rejected(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::URL, $this->notification($payment, 'settlement', ['transaction_id' => 'other-trx']))
            ->assertStatus(422);

        $this->assertSame('Pending', $reservation->fresh()->payment_status);
    }

    public function test_unknown_order_id_returns_404(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $payment->order_id = 'BP-UNKNOWN-12345678';

        $this->postJson(self::URL, $this->notification($payment, 'settlement'))->assertNotFound();
        $this->assertSame('Pending', $reservation->fresh()->payment_status);
    }

    public function test_incomplete_payload_returns_400(): void
    {
        $this->postJson(self::URL, ['order_id' => 'x'])->assertStatus(400);
    }

    public function test_failed_statuses_are_recorded_and_reservation_stays_unpaid(): void
    {
        foreach (['expire', 'cancel', 'deny', 'failure'] as $status) {
            $reservation = $this->reservation();
            $payment = $this->pendingPayment($reservation);

            $this->postJson(self::URL, $this->notification($payment, $status))
                ->assertOk()
                ->assertJsonPath('result', 'recorded');

            $payment->refresh();
            $this->assertSame($status, $payment->transaction_status);
            $this->assertNull($payment->paid_at);
            $this->assertSame($status, $payment->last_notification['transaction_status']);

            $this->assertDatabaseHas('reservations', [
                'id' => $reservation->id,
                'payment_status' => 'Pending',
                'status' => 'Pending',
            ]);
        }
    }

    public function test_duplicate_settlement_is_idempotent(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $payload = $this->notification($payment, 'settlement');

        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('result', 'paid');
        $paidAt = $payment->fresh()->paid_at;

        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('result', 'duplicate');
        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('result', 'duplicate');

        $this->assertTrue($paidAt->equalTo($payment->fresh()->paid_at));
        $this->assertSame(1, Payment::query()->count());
        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'payment_status' => 'Paid',
            'status' => 'Confirmed',
        ]);
    }

    public function test_duplicate_expire_returns_200(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $payload = $this->notification($payment, 'expire');

        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('result', 'recorded');
        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame('expire', $payment->fresh()->transaction_status);
    }

    public function test_late_expire_or_cancel_after_settlement_does_not_downgrade(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::URL, $this->notification($payment, 'settlement'))->assertOk();

        foreach (['expire', 'cancel', 'deny', 'pending'] as $late) {
            $this->postJson(self::URL, $this->notification($payment, $late))
                ->assertOk()
                ->assertJsonPath('result', 'ignored');
        }

        $payment->refresh();
        $this->assertSame('settlement', $payment->transaction_status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame('Paid', $reservation->fresh()->payment_status);
    }

    public function test_late_pending_after_expire_does_not_reopen_payment(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson(self::URL, $this->notification($payment, 'expire'))->assertOk();
        $this->postJson(self::URL, $this->notification($payment, 'pending'))
            ->assertOk()
            ->assertJsonPath('result', 'ignored');

        $this->assertSame('expire', $payment->fresh()->transaction_status);
    }

    public function test_settlement_after_manual_cash_confirmation_is_recorded_as_no_op(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['payment_status' => 'Paid'])
            ->assertOk()
            ->assertJsonPath('data.status', 'Confirmed');

        $this->postJson(self::URL, $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'already_paid');

        $payment->refresh();
        $this->assertSame('settlement', $payment->transaction_status);
        $this->assertNotNull($payment->paid_at);
        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'payment_status' => 'Paid',
            'status' => 'Confirmed',
        ]);
    }

    public function test_settlement_for_cancelled_reservation_is_recorded_for_review_only(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $reservation->update(['status' => 'Cancelled']);

        $this->postJson(self::URL, $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'needs_review');

        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'payment_status' => 'Pending',
            'status' => 'Cancelled',
        ]);
    }

    public function test_completion_still_requires_paid_before_and_after_webhook(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        Sanctum::actingAs($this->admin);

        // Selesai sebelum Paid tetap 422.
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Completed'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        // Notifikasi expire tidak membuka jalan ke Completed.
        $this->postJson(self::URL, $this->notification($payment, 'expire'))->assertOk();
        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Completed'])
            ->assertUnprocessable();

        // QR baru dibayar lewat webhook, setelah itu Selesai boleh.
        $second = $this->pendingPayment($reservation, ['order_id' => $reservation->booking_code.'-SECOND01', 'transaction_id' => 'trx-second']);
        $this->postJson(self::URL, $this->notification($second, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'paid');
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'Confirmed']);

        $this->putJson('/api/admin/reservations/'.$reservation->id, ['status' => 'Completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'Completed')
            ->assertJsonPath('data.payment_status', 'Paid');
    }

    public function test_dashboard_total_sales_includes_webhook_paid_reservations(): void
    {
        $cash = $this->reservation(['total_price' => 45000, 'payment_status' => 'Paid', 'status' => 'Confirmed']);
        $qris = $this->reservation(['total_price' => 50000]);
        $unpaid = $this->reservation(['total_price' => 70000]);
        $this->pendingPayment($unpaid);
        $payment = $this->pendingPayment($qris);

        $this->postJson(self::URL, $this->notification($payment, 'settlement'))->assertOk();

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.total_sales', 95000);

        $this->assertSame('Paid', $cash->fresh()->payment_status);
    }

    public function test_webhook_is_public_and_needs_no_token(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        // Tanpa Sanctum::actingAs dan tanpa header Authorization.
        $this->withHeaders(['Accept' => 'application/json'])
            ->post(self::URL, $this->notification($payment, 'pending'))
            ->assertOk();
    }

    public function test_separate_signature_secret_key_is_used_when_configured(): void
    {
        config(['services.midtrans.signature_key' => 'FAKE-SIGNATURE-SECRET-FOR-TESTS']);
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        // Ditandatangani dengan server key: ditolak, karena Signature Secret Key berbeda.
        $payload = $this->notification($payment, 'settlement');
        $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].$this->serverKey());
        $this->postJson(self::URL, $payload)->assertForbidden();
        $this->assertSame('Pending', $reservation->fresh()->payment_status);

        // Ditandatangani dengan Signature Secret Key: diterima.
        $this->postJson(self::URL, $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'paid');
        $this->assertSame('Paid', $reservation->fresh()->payment_status);
    }

    public function test_unconfigured_server_key_returns_503(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $payload = $this->notification($payment, 'settlement');

        config(['services.midtrans.server_key' => '']);

        $this->postJson(self::URL, $payload)->assertStatus(503);
        $this->assertSame('Pending', $reservation->fresh()->payment_status);
    }
}
