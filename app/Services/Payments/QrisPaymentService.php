<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\Reservation;
use App\Services\Midtrans\MidtransAmount;
use App\Services\Midtrans\MidtransClient;
use App\Services\Midtrans\MidtransException;
use App\Services\Notifications\ReceiptNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class QrisPaymentService
{
    /** Midtrans memakai WIB (GMT+7) untuk transaction_time, order_time, dan expiry_time. */
    public const MIDTRANS_TIMEZONE = 'Asia/Jakarta';

    /** QR yang tersisa kurang dari ini tidak dipakai ulang; dibuat QR baru. */
    private const REUSE_MIN_SECONDS_LEFT = 60;

    public function __construct(
        private readonly MidtransClient $midtrans,
        private readonly ReceiptNotifier $receipts,
    ) {}

    /**
     * Buat transaksi QRIS atau pakai ulang QR pending yang masih berlaku.
     *
     * @return array{payment: Payment, reused: bool}
     */
    public function createOrReuse(Reservation $reservation): array
    {
        return DB::transaction(function () use ($reservation) {
            // Kunci reservasi supaya dua klik bersamaan tidak membuat dua QR.
            $reservation = Reservation::query()->with('service:id,name')->lockForUpdate()->findOrFail($reservation->id);

            $this->assertPayable($reservation);
            $amount = $this->amountOf($reservation);

            $existing = Payment::query()
                ->where('reservation_id', $reservation->id)
                ->where('transaction_status', 'pending')
                ->whereNull('paid_at')
                ->where('expiry_time', '>', now()->addSeconds(self::REUSE_MIN_SECONDS_LEFT))
                ->latest('created_at')
                ->get()
                ->first(fn (Payment $payment) => $payment->amount() === $amount);

            if ($existing !== null) {
                return ['payment' => $existing, 'reused' => true];
            }

            $orderId = $this->newOrderId($reservation);
            $minutes = max(1, (int) config('services.midtrans.expiry_minutes', 15));
            $orderTime = Carbon::now(self::MIDTRANS_TIMEZONE);

            $response = $this->midtrans->charge([
                'payment_type' => 'qris',
                'transaction_details' => [
                    'order_id' => $orderId,
                    'gross_amount' => $amount,
                ],
                'item_details' => [[
                    'id' => (string) ($reservation->service_id ?? 'reservation'),
                    'price' => $amount,
                    'quantity' => 1,
                    'name' => Str::limit($reservation->service?->name ?? 'Reservasi '.$reservation->booking_code, 47),
                ]],
                'customer_details' => array_filter([
                    'first_name' => Str::limit((string) $reservation->customer_name, 47),
                    'phone' => $reservation->customer_phone,
                ]),
                'qris' => [
                    'acquirer' => (string) config('services.midtrans.qris_acquirer', 'gopay'),
                ],
                'custom_expiry' => [
                    'order_time' => $orderTime->format('Y-m-d H:i:s O'),
                    'expiry_duration' => $minutes,
                    'unit' => 'minute',
                ],
            ]);

            $payment = Payment::query()->create([
                'reservation_id' => $reservation->id,
                'provider' => 'midtrans',
                'order_id' => $orderId,
                'transaction_id' => $response['transaction_id'] ?? null,
                'payment_type' => $response['payment_type'] ?? 'qris',
                'acquirer' => $response['acquirer'] ?? config('services.midtrans.qris_acquirer'),
                'gross_amount' => $amount,
                'currency' => $response['currency'] ?? 'IDR',
                'transaction_status' => $response['transaction_status'] ?? 'pending',
                'fraud_status' => $response['fraud_status'] ?? null,
                'status_code' => isset($response['status_code']) ? (string) $response['status_code'] : null,
                'qr_string' => $response['qr_string'] ?? null,
                'qr_url' => $this->qrUrl($response),
                'expiry_time' => $this->parseMidtransTime($response['expiry_time'] ?? null)
                    ?? $orderTime->copy()->addMinutes($minutes)->setTimezone(config('app.timezone')),
                'raw_response' => $response,
            ]);

            return ['payment' => $payment, 'reused' => false];
        });
    }

    /**
     * Terapkan status dari Midtrans (notifikasi webhook atau GET status) ke
     * baris payment dan reservasi. Idempoten dan tidak pernah menurunkan Paid.
     *
     * @param  array<string, mixed>  $payload
     * @return string hasil: paid, already_paid, needs_review, duplicate, recorded, ignored
     */
    public function applyStatus(Payment $payment, array $payload): string
    {
        return DB::transaction(function () use ($payment, $payload) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $reservation = Reservation::query()->lockForUpdate()->find($payment->reservation_id);

            $status = strtolower((string) ($payload['transaction_status'] ?? ''));
            $fraud = isset($payload['fraud_status']) ? strtolower((string) $payload['fraud_status']) : null;
            $statusCode = isset($payload['status_code']) ? (string) $payload['status_code'] : null;
            $isSuccess = in_array($status, Payment::SUCCESS_STATUSES, true)
                && ($fraud === null || $fraud === 'accept')
                && $statusCode === '200';

            $payment->last_notification = $payload;
            $payment->last_notified_at = now();
            $payment->transaction_id ??= $payload['transaction_id'] ?? null;

            // Sudah lunas: jangan pernah turun karena expire/cancel/deny yang terlambat.
            if ($payment->isPaid()) {
                if (in_array($status, Payment::REFUND_STATUSES, true)) {
                    // Dicatat saja; status reservasi (Refunded) tetap keputusan admin.
                    $payment->transaction_status = $status;
                    $payment->status_code = $statusCode;
                    $payment->save();

                    return 'recorded';
                }

                $payment->save();

                return $isSuccess ? 'duplicate' : 'ignored';
            }

            if ($isSuccess) {
                $payment->transaction_status = $status;
                $payment->fraud_status = $fraud;
                $payment->status_code = $statusCode;
                $payment->paid_at = $this->parseMidtransTime($payload['settlement_time'] ?? null) ?? now();
                $payment->save();

                return $this->markReservationPaid($reservation);
            }

            $final = in_array($payment->transaction_status, [...Payment::FAILED_STATUSES, Payment::CANCEL_REQUESTED], true);

            if ($status === $payment->transaction_status) {
                $payment->save();

                return 'duplicate';
            }

            if (in_array($status, Payment::FAILED_STATUSES, true)) {
                $payment->transaction_status = $status;
                $payment->fraud_status = $fraud;
                $payment->status_code = $statusCode;
                $payment->save();

                return 'recorded';
            }

            if ($status === 'pending' && ! $final) {
                $payment->transaction_status = 'pending';
                $payment->status_code = $statusCode;
                $payment->save();

                return 'recorded';
            }

            // pending yang datang terlambat setelah expire, atau status lain
            // (authorize, refund sebelum lunas, dsb.): simpan payload saja.
            $payment->save();

            return 'ignored';
        });
    }

    /**
     * Tanya status ke Midtrans (GET /v2/{order_id}/status) lalu terapkan lewat applyStatus.
     *
     * Respons datang langsung dari Midtrans (server ke server lewat HTTPS dengan
     * server key), jadi menurut dokumentasi Midtrans sudah dapat dipercaya. Tetap
     * dicek order_id dan nominal. Signature hanya dicek bila MIDTRANS_SIGNATURE_KEY
     * diisi, karena pada akun baru Signature Secret Key berbeda dari server key.
     *
     * @return string|null pesan error, null bila status berhasil diterapkan
     */
    public function syncFromMidtrans(Payment $payment): ?string
    {
        try {
            $body = $this->midtrans->status($payment->order_id);
        } catch (MidtransException $e) {
            return $e->getMessage();
        }

        $orderId = (string) ($body['order_id'] ?? '');
        $gross = (string) ($body['gross_amount'] ?? '');

        if ($orderId !== $payment->order_id || ! MidtransAmount::matches($gross, $payment->amount())) {
            return 'Data status dari Midtrans tidak cocok dengan transaksi.';
        }

        if (filled(config('services.midtrans.signature_key')) && isset($body['signature_key']) && ! $this->midtrans->verifySignature(
            $orderId,
            (string) ($body['status_code'] ?? ''),
            $gross,
            (string) $body['signature_key'],
        )) {
            return 'Signature status dari Midtrans tidak valid.';
        }

        $this->applyStatus($payment, $body);

        return null;
    }

    /**
     * Sama seperti "Konfirmasi Bayar" admin: Pending -> Paid, status Pending -> Confirmed,
     * tidak pernah Completed.
     */
    private function markReservationPaid(?Reservation $reservation): string
    {
        if ($reservation === null) {
            return 'needs_review';
        }

        if ($reservation->payment_status === 'Paid') {
            return 'already_paid';
        }

        // Dana masuk tetapi reservasi sudah dibatalkan/di-refund/selesai:
        // jangan ubah reservasi, admin yang menindaklanjuti (misalnya refund).
        if (
            in_array($reservation->status, ['Cancelled', 'Completed'], true)
            || ! in_array($reservation->payment_status, [null, 'Pending'], true)
        ) {
            return 'needs_review';
        }

        $changes = ['payment_status' => 'Paid'];

        if ($reservation->status === 'Pending') {
            $changes['status'] = 'Confirmed';
        }

        $reservation->update($changes);

        // Hanya di transisi nyata ke Paid, jadi notifikasi/refresh/konfirmasi manual berikutnya tidak mengirim ulang.
        $this->receipts->paid($reservation);

        return 'paid';
    }

    public function assertPayable(Reservation $reservation): void
    {
        if (in_array($reservation->status, ['Cancelled', 'Completed'], true)) {
            throw ValidationException::withMessages([
                'reservation' => 'Reservasi yang sudah '.$reservation->status.' tidak bisa dibayar.',
            ]);
        }

        if ($reservation->payment_status === 'Paid') {
            throw ValidationException::withMessages([
                'reservation' => 'Reservasi ini sudah lunas.',
            ]);
        }

        if (! in_array($reservation->payment_status, [null, 'Pending'], true)) {
            throw ValidationException::withMessages([
                'reservation' => 'Reservasi dengan status pembayaran '.$reservation->payment_status.' tidak bisa dibayar.',
            ]);
        }
    }

    /** Nominal diambil dari total_price di database, tidak pernah dari request. */
    private function amountOf(Reservation $reservation): int
    {
        $price = (float) $reservation->total_price;
        $amount = (int) round($price);

        if ($amount < 1 || abs($price - $amount) > 0.001) {
            throw ValidationException::withMessages([
                'reservation' => 'Total harga reservasi tidak valid untuk QRIS (harus rupiah bulat lebih dari 0).',
            ]);
        }

        return $amount;
    }

    /**
     * order_id unik per percobaan, maksimal 50 karakter, karakter yang diizinkan
     * Midtrans saja. Contoh: BP-AB12CD-M4X9K2QZ.
     */
    private function newOrderId(Reservation $reservation): string
    {
        $prefix = preg_replace('/[^A-Za-z0-9\-_.~]/', '', (string) $reservation->booking_code) ?: 'BP';
        $prefix = substr($prefix, 0, 40);

        do {
            $orderId = $prefix.'-'.strtoupper(Str::random(8));
        } while (Payment::query()->where('order_id', $orderId)->exists());

        return $orderId;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function qrUrl(array $response): ?string
    {
        $actions = is_array($response['actions'] ?? null) ? $response['actions'] : [];

        foreach (['generate-qr-code', 'generate-qr-code-v2'] as $name) {
            foreach ($actions as $action) {
                if (is_array($action) && ($action['name'] ?? null) === $name && is_string($action['url'] ?? null)) {
                    return $action['url'];
                }
            }
        }

        return null;
    }

    private function parseMidtransTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value, self::MIDTRANS_TIMEZONE)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
