<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Reservation;
use App\Services\Midtrans\MidtransClient;
use App\Services\Midtrans\MidtransException;
use App\Services\Payments\QrisPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(
        private readonly QrisPaymentService $payments,
        private readonly MidtransClient $midtrans,
    ) {}

    /**
     * POST /api/reservations/{id}/payments/qris
     * Pemilik reservasi atau admin. Nominal dari total_price di database.
     */
    public function createQris(Request $request, string $id): JsonResponse
    {
        $reservation = $this->findAccessible($request, $id);

        if (! $reservation) {
            return $this->notFound();
        }

        // Validasi status lebih dulu supaya 422 tetap keluar walau Midtrans belum dikonfigurasi.
        $this->payments->assertPayable($reservation);

        if (! $this->midtrans->isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'Pembayaran QRIS belum dikonfigurasi di server.',
            ], 503);
        }

        try {
            ['payment' => $payment, 'reused' => $reused] = $this->payments->createOrReuse($reservation);
        } catch (MidtransException $e) {
            Log::warning('Midtrans QRIS charge gagal', [
                'reservation_id' => $reservation->id,
                'gateway_status_code' => $e->gatewayStatusCode,
                'gateway_message' => $e->gatewayMessage,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'gateway_status_code' => $e->gatewayStatusCode,
                'gateway_message' => $e->gatewayMessage,
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => $reused
                ? 'QRIS yang masih berlaku dipakai ulang.'
                : 'Transaksi QRIS berhasil dibuat.',
            'data' => $this->payload($payment, $reservation->fresh(), $reused),
        ], $reused ? 200 : 201);
    }

    /**
     * GET /api/reservations/{id}/payments/qris
     * Status pembayaran QRIS terakhir untuk polling frontend.
     * ?refresh=1 menanyakan GET status ke Midtrans bila masih pending.
     */
    public function status(Request $request, string $id): JsonResponse
    {
        $reservation = $this->findAccessible($request, $id);

        if (! $reservation) {
            return $this->notFound();
        }

        $payment = Payment::query()
            ->where('reservation_id', $reservation->id)
            ->latest('created_at')
            ->first();

        $refreshError = null;

        if ($payment !== null && $request->boolean('refresh') && $payment->isPending()) {
            $refreshError = $this->payments->syncFromMidtrans($payment);
            $payment->refresh();
        }

        $data = $this->payload($payment, $reservation->fresh());

        if ($refreshError !== null) {
            $data['refresh_error'] = $refreshError;
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    private function findAccessible(Request $request, string $id): ?Reservation
    {
        $user = $request->user();
        $query = Reservation::query();

        // Reservasi orang lain dijawab 404, sama seperti /my-reservations/{id}.
        if (! $user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        return $query->find($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(?Payment $payment, Reservation $reservation, ?bool $reused = null): array
    {
        $data = [
            'payment' => $payment?->toApi(),
            'reservation' => [
                'id' => $reservation->id,
                'booking_code' => $reservation->booking_code,
                'status' => $reservation->status,
                'payment_status' => $reservation->payment_status,
                'total_price' => (int) round((float) $reservation->total_price),
            ],
        ];

        if ($reused !== null) {
            $data['reused'] = $reused;
        }

        return $data;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Reservasi tidak ditemukan.'], 404);
    }
}
