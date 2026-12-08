<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateReservationRequest;
use App\Models\Reservation;
use App\Services\Notifications\ReceiptNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminReservationController extends Controller
{
    public function __construct(private readonly ReceiptNotifier $receipts) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'status' => ['sometimes', Rule::in(Reservation::STATUSES)],
            'payment_status' => ['sometimes', Rule::in(Reservation::PAYMENT_STATUSES)],
        ]);

        $query = Reservation::with('service')
            ->orderByDesc('booking_date')
            ->orderByDesc('booking_time');

        if (isset($filters['date'])) {
            $query->where('booking_date', $filters['date']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['payment_status'])) {
            $query->where('payment_status', $filters['payment_status']);
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate(20),
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $reservation = Reservation::with('service')->find($id);

        if (! $reservation) {
            return response()->json(['success' => false, 'message' => 'Reservasi tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'data' => $reservation]);
    }

    // Admin hanya boleh mengubah status dan pembayaran, bukan data pelanggan atau harga.
    // Konfirmasi bayar dan selesai adalah dua langkah: {payment_status: Paid}, lalu {status: Completed}.
    public function update(UpdateReservationRequest $request, string $id): JsonResponse
    {
        $reservation = Reservation::find($id);

        if (! $reservation) {
            return response()->json(['success' => false, 'message' => 'Reservasi tidak ditemukan.'], 404);
        }

        $data = $request->validated();

        // Enum Confirmed sudah ada. Payload konfirmasi tidak mengirim status,
        // jadi reservasi Pending naik ke Confirmed dan tidak langsung Completed.
        if (
            ($data['payment_status'] ?? null) === 'Paid'
            && ! array_key_exists('status', $data)
            && $reservation->status === 'Pending'
        ) {
            $data['status'] = 'Confirmed';
        }

        $wasPaid = $reservation->payment_status === 'Paid';
        $wasCancelled = $reservation->status === 'Cancelled';

        $reservation->update($data);

        // Email hanya pada transisi nyata, jadi PUT berulang tidak mengirim ulang.
        if (! $wasPaid && $reservation->payment_status === 'Paid') {
            $this->receipts->paid($reservation);
        }

        if (! $wasCancelled && $reservation->status === 'Cancelled') {
            $this->receipts->cancelled($reservation);
        }

        return response()->json([
            'success' => true,
            'message' => 'Reservasi berhasil diperbarui.',
            'data' => $reservation->fresh()->load('service'),
        ]);
    }
}
