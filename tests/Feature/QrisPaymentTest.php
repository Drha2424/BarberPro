<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

class QrisPaymentTest extends TestCase
{
    use BuildsPayments, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPaymentFixtures();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function chargeResponse(array $overrides = []): array
    {
        return array_merge([
            'status_code' => '201',
            'status_message' => 'QRIS transaction is created',
            'transaction_id' => '0d8178e1-c6c7-4ab4-81a6-893be9d924ab',
            'order_id' => 'will-be-replaced',
            'merchant_id' => 'M099098',
            'gross_amount' => '50000.00',
            'currency' => 'IDR',
            'payment_type' => 'qris',
            'transaction_time' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'transaction_status' => 'pending',
            'fraud_status' => 'accept',
            'acquirer' => 'gopay',
            'qr_string' => '00020101021226620014COM.GO-JEK.WWW011993600914TEST',
            'actions' => [
                [
                    'name' => 'generate-qr-code',
                    'method' => 'GET',
                    'url' => 'https://api.sandbox.midtrans.com/v2/qris/0d8178e1-c6c7-4ab4-81a6-893be9d924ab/qr-code',
                ],
            ],
        ], $overrides);
    }

    private function fakeChargeSuccess(array $overrides = []): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => function (Request $request) use ($overrides) {
                return Http::response($this->chargeResponse(array_merge([
                    'order_id' => $request['transaction_details']['order_id'],
                ], $overrides)), 200);
            },
        ]);
    }

    public function test_owner_can_create_qris_with_amount_from_database(): void
    {
        $this->fakeChargeSuccess();
        $reservation = $this->reservation(['total_price' => 50000]);

        Sanctum::actingAs($this->customer);

        // Nominal dari request diabaikan; yang dipakai total_price di database.
        $response = $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris', [
            'gross_amount' => 1000,
            'amount' => 1000,
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reused', false)
            ->assertJsonPath('data.payment.amount', 50000)
            ->assertJsonPath('data.payment.transaction_status', 'pending')
            ->assertJsonPath('data.payment.qr_string', '00020101021226620014COM.GO-JEK.WWW011993600914TEST')
            ->assertJsonPath('data.payment.qr_url', 'https://api.sandbox.midtrans.com/v2/qris/0d8178e1-c6c7-4ab4-81a6-893be9d924ab/qr-code')
            ->assertJsonPath('data.reservation.payment_status', 'Pending');

        $orderId = $response->json('data.payment.order_id');
        $this->assertStringStartsWith($reservation->booking_code.'-', $orderId);
        $this->assertLessThanOrEqual(50, strlen($orderId));
        $this->assertNotNull($response->json('data.payment.expiry_time'));

        Http::assertSent(function (Request $request) use ($orderId) {
            return $request->url() === 'https://api.sandbox.midtrans.com/v2/charge'
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode($this->serverKey().':'))
                && $request['payment_type'] === 'qris'
                && $request['transaction_details']['order_id'] === $orderId
                && $request['transaction_details']['gross_amount'] === 50000
                && $request['item_details'][0]['price'] === 50000
                && $request['qris']['acquirer'] === 'gopay'
                && $request['custom_expiry']['expiry_duration'] === 15
                && $request['custom_expiry']['unit'] === 'minute';
        });

        $this->assertDatabaseHas('payments', [
            'reservation_id' => $reservation->id,
            'order_id' => $orderId,
            'transaction_id' => '0d8178e1-c6c7-4ab4-81a6-893be9d924ab',
            'transaction_status' => 'pending',
        ]);
    }

    public function test_admin_can_create_qris_for_any_reservation(): void
    {
        $this->fakeChargeSuccess();
        $reservation = $this->reservation(['user_id' => null]);

        Sanctum::actingAs($this->admin);

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertCreated()
            ->assertJsonPath('data.payment.amount', 50000);
    }

    public function test_pending_unexpired_qris_is_reused_instead_of_charging_again(): void
    {
        $this->fakeChargeSuccess();
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);

        $first = $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')->assertCreated();
        $second = $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertOk()
            ->assertJsonPath('data.reused', true);

        $this->assertSame($first->json('data.payment.order_id'), $second->json('data.payment.order_id'));
        Http::assertSentCount(1);
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_expired_qris_is_regenerated_with_a_new_order_id(): void
    {
        $this->fakeChargeSuccess();
        $reservation = $this->reservation();
        $old = $this->pendingPayment($reservation, [
            'transaction_status' => 'expire',
            'expiry_time' => now()->subMinute(),
        ]);

        Sanctum::actingAs($this->customer);

        $response = $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertCreated()
            ->assertJsonPath('data.reused', false);

        $this->assertNotSame($old->order_id, $response->json('data.payment.order_id'));
        $this->assertSame(2, Payment::query()->count());
    }

    public function test_midtrans_error_returns_502_without_leaking_the_key(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '401',
                'status_message' => 'Access denied due to unauthorized transaction, please check client or server key',
            ], 401),
        ]);
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);

        $response = $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris');

        $response->assertStatus(502)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Gagal membuat transaksi QRIS di Midtrans.')
            ->assertJsonPath('gateway_status_code', '401');
        $this->assertStringNotContainsString($this->serverKey(), $response->getContent());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_midtrans_body_error_with_http_200_returns_502(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '406',
                'status_message' => 'Duplicate order ID',
            ], 200),
        ]);
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertStatus(502)
            ->assertJsonPath('gateway_status_code', '406');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_midtrans_connection_failure_returns_502(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::failedConnection(),
        ]);
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertStatus(502)
            ->assertJsonPath('message', 'Tidak dapat terhubung ke Midtrans.');
    }

    public function test_paid_cancelled_or_completed_reservation_is_rejected(): void
    {
        Http::fake();

        Sanctum::actingAs($this->customer);

        foreach ([
            ['status' => 'Confirmed', 'payment_status' => 'Paid'],
            ['status' => 'Cancelled', 'payment_status' => 'Pending'],
            ['status' => 'Completed', 'payment_status' => 'Paid'],
            ['status' => 'Confirmed', 'payment_status' => 'Refunded'],
        ] as $state) {
            $reservation = $this->reservation($state);

            $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['reservation']);
        }

        Http::assertNothingSent();
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_guest_cannot_create_qris(): void
    {
        Http::fake();
        $reservation = $this->reservation();

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_other_customer_cannot_create_or_read_qris(): void
    {
        Http::fake();
        $reservation = $this->reservation();
        $this->pendingPayment($reservation);

        Sanctum::actingAs($this->otherCustomer);

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertNotFound()
            ->assertJsonPath('message', 'Reservasi tidak ditemukan.');
        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris')->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_unconfigured_server_key_returns_503(): void
    {
        Http::fake();
        config(['services.midtrans.server_key' => null]);
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')->assertStatus(503);

        Http::assertNothingSent();
    }

    public function test_production_flag_switches_base_url(): void
    {
        config(['services.midtrans.is_production' => true]);
        Http::fake([
            'https://api.midtrans.com/v2/charge' => fn (Request $request) => Http::response(
                $this->chargeResponse(['order_id' => $request['transaction_details']['order_id']])
            ),
        ]);
        $reservation = $this->reservation();

        Sanctum::actingAs($this->customer);

        $this->postJson('/api/reservations/'.$reservation->id.'/payments/qris')->assertCreated();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.midtrans.com/'));
    }

    public function test_status_endpoint_returns_latest_payment_and_reservation_status(): void
    {
        Http::fake();
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertOk()
            ->assertJsonPath('data.payment.order_id', $payment->order_id)
            ->assertJsonPath('data.payment.transaction_status', 'pending')
            ->assertJsonPath('data.payment.is_paid', false)
            ->assertJsonPath('data.payment.is_expired', false)
            ->assertJsonPath('data.reservation.payment_status', 'Pending');

        Http::assertNothingSent();
    }

    public function test_status_endpoint_without_payment_returns_null_payment(): void
    {
        $reservation = $this->reservation();

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris')
            ->assertOk()
            ->assertJsonPath('data.payment', null)
            ->assertJsonPath('data.reservation.payment_status', 'Pending');
    }

    public function test_status_refresh_applies_settlement_from_midtrans_get_status(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $body = $this->notification($payment, 'settlement');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->order_id.'/status' => Http::response($body),
        ]);

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris?refresh=1')
            ->assertOk()
            ->assertJsonPath('data.payment.transaction_status', 'settlement')
            ->assertJsonPath('data.payment.is_paid', true)
            ->assertJsonPath('data.reservation.payment_status', 'Paid')
            ->assertJsonPath('data.reservation.status', 'Confirmed');
    }

    public function test_status_refresh_ignores_mismatched_amount(): void
    {
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $body = $this->notification($payment, 'settlement', ['gross_amount' => '1000.00']);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->order_id.'/status' => Http::response($body),
        ]);

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris?refresh=1')
            ->assertOk()
            ->assertJsonPath('data.payment.transaction_status', 'pending')
            ->assertJsonPath('data.reservation.payment_status', 'Pending')
            ->assertJsonPath('data.refresh_error', 'Data status dari Midtrans tidak cocok dengan transaksi.');
    }

    public function test_status_refresh_checks_signature_when_signature_key_is_configured(): void
    {
        config(['services.midtrans.signature_key' => 'FAKE-SIGNATURE-SECRET-FOR-TESTS']);
        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);
        $body = $this->notification($payment, 'settlement', ['signature_key' => str_repeat('b', 128)]);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->order_id.'/status' => Http::response($body),
        ]);

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/reservations/'.$reservation->id.'/payments/qris?refresh=1')
            ->assertOk()
            ->assertJsonPath('data.payment.transaction_status', 'pending')
            ->assertJsonPath('data.reservation.payment_status', 'Pending')
            ->assertJsonPath('data.refresh_error', 'Signature status dari Midtrans tidak valid.');
    }
}
