<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\Reservation;
use App\Services\Midtrans\MidtransClient;
use App\Services\Midtrans\MidtransException;
use App\Services\Notifications\ReceiptNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Pembatalan reservasi oleh pelanggan.
 *
 * Satu DB::transaction: kunci baris reservasi dan semua payment pending (lockForUpdate),
 * batalkan QRIS pending di Midtrans (POST /v2/{order_id}/cancel), lalu tandai reservasi Cancelled.
 *
 * Kegagalan Midtrans:
 * - Midtrans menolak karena sudah dibayar (settlement): reservasi TIDAK dibatalkan, status terbaru
 *   diterapkan (reservasi jadi Paid) dan hasilnya 'payment_received' (HTTP 409).
 * - Sudah expire/cancel/deny di Midtrans: payment dicatat sesuai status itu, reservasi dibatalkan.
 * - Masih pending atau Midtrans tidak terjangkau: reservasi tetap dibatalkan, payment ditandai
 *   'cancel_requested'. QR akan expire sendiri; bila terlanjur dibayar, webhook settlement masuk
 *   jalur needs_review (reservasi tetap Cancelled, admin menindaklanjuti refund manual).
 */
class ReservationCancellationService
{
    public const CANCELLED = 'cancelled';

    public const PAYMENT_RECEIVED = 'payment_received';

    public const NOT_FOUND = 'not_found';

    public function __construct(
        private readonly MidtransClient $midtrans,
        private readonly QrisPaymentService $payments,
        private readonly ReceiptNotifier $receipts,
    ) {}

    /**
     * @return array{outcome: string, reservation: ?Reservation, payment: ?Payment, payment_cancellation: string}
     */
    public function cancelByOwner(string $reservationId, string $userId, ?string $reason): array
    {
        return DB::transaction(function () use ($reservationId, $userId, $reason) {
            $reservation = Reservation::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->find($reservationId);

            if ($reservation === null) {
                return $this->result(self::NOT_FOUND, null);
            }

            $this->assertCancellable($reservation);

            $pending = Payment::query()
                ->where('reservation_id', $reservation->id)
                ->where('transaction_status', 'pending')
                ->whereNull('paid_at')
                ->lockForUpdate()
                ->get();

            $paymentCancellation = 'none';
            $lastPayment = null;

            foreach ($pending as $payment) {
                $state = $this->cancelPayment($payment);
                $lastPayment = $payment->fresh();

                if ($state === 'already_paid') {
                    return $this->result(self::PAYMENT_RECEIVED, $reservation->fresh(), $lastPayment, 'none');
                }

                // cancel_requested menang atas cancelled agar frontend tahu ada yang perlu dicek
                if ($paymentCancellation !== Payment::CANCEL_REQUESTED) {
                    $paymentCancellation = $state;
                }
            }

            $reservation->update([
                'status' => 'Cancelled',
                'cancellation_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'cancelled_at' => now(),
            ]);

            $this->receipts->cancelled($reservation);

            return $this->result(self::CANCELLED, $reservation->fresh(), $lastPayment, $paymentCancellation);
        });
    }

    /**
     * Pelanggan tidak boleh membatalkan sendiri reservasi yang sudah dibayar (refund manual lewat admin),
     * sudah selesai/dibatalkan, atau berstatus pembayaran selain Pending (termasuk Refunded).
     */
    private function assertCancellable(Reservation $reservation): void
    {
        if ($reservation->payment_status === 'Paid') {
            throw ValidationException::withMessages([
                'reservation' => 'Reservasi yang sudah dibayar tidak bisa dibatalkan sendiri. Hubungi admin untuk pembatalan dan pengembalian dana.',
            ]);
        }

        if ($reservation->status === 'Cancelled') {
            throw ValidationException::withMessages(['reservation' => 'Reservasi ini sudah dibatalkan.']);
        }

        if ($reservation->status === 'Completed') {
            throw ValidationException::withMessages(['reservation' => 'Reservasi yang sudah selesai tidak bisa dibatalkan.']);
        }

        if (! in_array($reservation->payment_status, [null, 'Pending'], true)) {
            throw ValidationException::withMessages([
                'reservation' => 'Reservasi dengan status pembayaran '.$reservation->payment_status.' tidak bisa dibatalkan sendiri. Hubungi admin.',
            ]);
        }
    }

    /**
     * @return string cancelled | cancel_requested | already_paid
     */
    private function cancelPayment(Payment $payment): string
    {
        try {
            $response = $this->midtrans->cancel($payment->order_id);

            $payment->transaction_status = 'cancel';
            $payment->status_code = isset($response['status_code']) ? (string) $response['status_code'] : $payment->status_code;
            $payment->save();

            return 'cancelled';
        } catch (MidtransException $e) {
            Log::warning('Midtrans cancel QRIS ditolak/gagal, cek status terbaru.', [
                'order_id' => $payment->order_id,
                'gateway_status_code' => $e->gatewayStatusCode,
                'gateway_message' => $e->gatewayMessage,
            ]);
        }

        // Cek status terbaru; applyStatus memakai transaksi bersarang pada koneksi yang sama.
        $syncError = $this->payments->syncFromMidtrans($payment);
        $payment->refresh();

        if ($payment->isPaid()) {
            return 'already_paid';
        }

        if ($syncError === null && in_array($payment->transaction_status, Payment::FAILED_STATUSES, true)) {
            return 'cancelled';
        }

        $payment->transaction_status = Payment::CANCEL_REQUESTED;
        $payment->save();

        Log::warning('Payment ditandai cancel_requested; perlu dicek bila nanti ada notifikasi settlement.', [
            'order_id' => $payment->order_id,
            'reservation_id' => $payment->reservation_id,
        ]);

        return Payment::CANCEL_REQUESTED;
    }

    /**
     * @return array{outcome: string, reservation: ?Reservation, payment: ?Payment, payment_cancellation: string}
     */
    private function result(string $outcome, ?Reservation $reservation, ?Payment $payment = null, string $paymentCancellation = 'none'): array
    {
        return [
            'outcome' => $outcome,
            'reservation' => $reservation,
            'payment' => $payment,
            'payment_cancellation' => $paymentCancellation,
        ];
    }
}
