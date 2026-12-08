<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Midtrans\MidtransAmount;
use App\Services\Midtrans\MidtransClient;
use App\Services\Payments\QrisPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/payments/midtrans/notification
 *
 * Publik (Midtrans tidak mengirim header auth). Keaslian dibuktikan lewat
 * signature_key. Respons 2xx membuat Midtrans berhenti mengirim ulang.
 */
class MidtransNotificationController extends Controller
{
    public function __construct(
        private readonly MidtransClient $midtrans,
        private readonly QrisPaymentService $payments,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->json()->all();

        if ($payload === []) {
            $payload = $request->all();
        }

        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key', 'transaction_status'] as $field) {
            if (! isset($payload[$field]) || ! is_scalar($payload[$field]) || (string) $payload[$field] === '') {
                return $this->reply(400, 'Payload notifikasi tidak lengkap.');
            }
        }

        if (! $this->midtrans->isConfigured()) {
            Log::error('Notifikasi Midtrans diterima tetapi MIDTRANS_SERVER_KEY belum diisi.');

            return $this->reply(503, 'Pembayaran belum dikonfigurasi di server.');
        }

        // String persis seperti yang dikirim Midtrans, misalnya gross_amount "50000.00".
        $orderId = (string) $payload['order_id'];
        $statusCode = (string) $payload['status_code'];
        $grossAmount = (string) $payload['gross_amount'];

        if (! $this->midtrans->verifySignature($orderId, $statusCode, $grossAmount, (string) $payload['signature_key'])) {
            Log::warning('Notifikasi Midtrans dengan signature tidak valid ditolak.', ['order_id' => $orderId]);

            return $this->reply(403, 'Signature tidak valid.');
        }

        $payment = Payment::query()->where('order_id', $orderId)->first();

        if ($payment === null) {
            return $this->reply(404, 'Transaksi tidak ditemukan.');
        }

        if (! MidtransAmount::matches($grossAmount, $payment->amount())) {
            Log::warning('Nominal notifikasi Midtrans tidak cocok.', [
                'order_id' => $orderId,
                'expected' => $payment->amount(),
                'received' => $grossAmount,
            ]);

            return $this->reply(422, 'Nominal tidak cocok dengan transaksi.');
        }

        $transactionId = $payload['transaction_id'] ?? null;

        if ($payment->transaction_id !== null && is_scalar($transactionId) && (string) $transactionId !== $payment->transaction_id) {
            return $this->reply(422, 'transaction_id tidak cocok dengan transaksi.');
        }

        $result = $this->payments->applyStatus($payment, $payload);

        if ($result === 'needs_review') {
            Log::warning('Pembayaran Midtrans lunas untuk reservasi yang tidak bisa diubah ke Paid.', [
                'order_id' => $orderId,
                'reservation_id' => $payment->reservation_id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Notifikasi diterima.',
            'result' => $result,
        ]);
    }

    private function reply(int $status, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
