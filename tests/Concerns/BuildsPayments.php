<?php

namespace Tests\Concerns;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;

trait BuildsPayments
{
    protected User $admin;

    protected User $customer;

    protected User $otherCustomer;

    protected Service $service;

    private int $sequence = 0;

    protected function setUpPaymentFixtures(): void
    {
        $this->admin = User::factory()->admin()->create();
        $this->customer = User::factory()->create();
        $this->otherCustomer = User::factory()->create();
        $this->service = Service::query()->create([
            'name' => 'Signature Cut',
            'price' => 50000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function reservation(array $overrides = []): Reservation
    {
        $this->sequence++;

        return Reservation::query()->create(array_merge([
            'user_id' => $this->customer->id,
            'booking_code' => sprintf('BP-T%05d', $this->sequence),
            'customer_name' => 'Nita Wijaya',
            'customer_phone' => '081234567890',
            'service_id' => $this->service->id,
            'booking_date' => now()->toDateString(),
            'booking_time' => '10:00:00',
            'notes' => null,
            'payment_method' => 'QRIS',
            'total_price' => 50000,
            'status' => 'Pending',
            'payment_status' => 'Pending',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function pendingPayment(Reservation $reservation, array $overrides = []): Payment
    {
        return Payment::query()->create(array_merge([
            'reservation_id' => $reservation->id,
            'order_id' => $reservation->booking_code.'-TESTPAY'.$this->sequence,
            'transaction_id' => 'trx-'.$reservation->booking_code,
            'payment_type' => 'qris',
            'acquirer' => 'gopay',
            'gross_amount' => (int) $reservation->total_price,
            'transaction_status' => 'pending',
            'status_code' => '201',
            'qr_string' => '00020101021226620014COM.GO-JEK.WWW0118TEST',
            'qr_url' => 'https://api.sandbox.midtrans.com/v2/qris/trx/qr-code',
            'expiry_time' => now()->addMinutes(15),
        ], $overrides));
    }

    protected function serverKey(): string
    {
        return (string) config('services.midtrans.server_key');
    }

    protected function signatureSecret(): string
    {
        return (string) (config('services.midtrans.signature_key') ?: config('services.midtrans.server_key'));
    }

    /**
     * Payload notifikasi Midtrans dengan signature yang dihitung dari server key test.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function notification(Payment $payment, string $status, array $overrides = []): array
    {
        $statusCode = match ($status) {
            'settlement', 'capture' => '200',
            'pending' => '201',
            'deny' => '202',
            default => '202',
        };

        $payload = array_merge([
            'transaction_time' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'transaction_status' => $status,
            'transaction_id' => $payment->transaction_id,
            'status_message' => 'midtrans payment notification',
            'status_code' => $statusCode,
            'payment_type' => 'qris',
            'order_id' => $payment->order_id,
            'merchant_id' => 'M000000',
            'gross_amount' => number_format($payment->amount(), 2, '.', ''),
            'fraud_status' => 'accept',
            'currency' => 'IDR',
            'acquirer' => 'gopay',
        ], $overrides);

        if (! array_key_exists('signature_key', $overrides)) {
            $payload['signature_key'] = hash(
                'sha512',
                $payload['order_id'].$payload['status_code'].$payload['gross_amount'].$this->signatureSecret()
            );
        }

        return $payload;
    }
}
