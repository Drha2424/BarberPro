<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    /**
     * Timezone bisnis barbershop (WITA, UTC+8). "Hari ini" tidak mengikuti UTC.
     */
    public const BUSINESS_TIMEZONE = 'Asia/Makassar';

    public function index(): JsonResponse
    {
        $today = Carbon::now(self::BUSINESS_TIMEZONE)->toDateString();

        // Semua total_price ber-payment_status Paid, kecuali status Cancelled.
        // Refunded sudah tersisih karena payment_status-nya bukan Paid.
        $totalSales = Reservation::query()
            ->where('payment_status', 'Paid')
            ->where('status', '!=', 'Cancelled')
            ->sum('total_price');

        $reservations = Reservation::query()
            ->with('service:id,name')
            ->where('booking_date', $today)
            ->orderBy('booking_time')
            ->orderBy('id')
            ->get()
            ->map(fn (Reservation $reservation) => [
                'id' => $reservation->id,
                'customer_name' => $reservation->customer_name,
                'booking_date' => $this->formatDate($reservation->booking_date),
                'booking_time' => $this->formatTime($reservation->booking_time),
                'service' => $reservation->service === null ? null : [
                    'id' => $reservation->service->id,
                    'name' => $reservation->service->name,
                ],
                'payment_status' => $reservation->payment_status,
                'status' => $reservation->status,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'total_reservations' => Reservation::query()->count(),
                'total_sales' => $this->amount($totalSales),
                'today' => [
                    'count' => $reservations->count(),
                    'date' => $today,
                    'reservations' => $reservations->all(),
                ],
            ],
        ]);
    }

    private function amount(mixed $value): int|float
    {
        $amount = round((float) $value, 2);

        return abs($amount - round($amount)) < 0.001 ? (int) round($amount) : $amount;
    }

    private function formatDate(mixed $date): string
    {
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return substr((string) $date, 0, 10);
    }

    private function formatTime(mixed $time): string
    {
        if ($time instanceof \DateTimeInterface) {
            return $time->format('H:i:s');
        }

        $value = (string) $time;

        if (preg_match('/(\d{2}:\d{2}:\d{2})/', $value, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/^\d{2}:\d{2}$/', $value) === 1) {
            return $value.':00';
        }

        return $value;
    }
}
