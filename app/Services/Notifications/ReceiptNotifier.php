<?php

namespace App\Services\Notifications;

use App\Mail\PaymentReceivedMail;
use App\Mail\ReservationCancelledMail;
use App\Mail\ReservationCreatedMail;
use App\Mail\ReservationMail;
use App\Models\Reservation;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Mengirim email struk ke email akun pelanggan.
 *
 * - Dikirim setelah commit (DB::afterCommit): transaksi yang di-rollback tidak mengirim apa pun.
 * - Semua kegagalan ditangkap dan dicatat; email tidak pernah menggagalkan booking/pembayaran.
 * - Pemanggil bertanggung jawab memanggil ini hanya saat transisi benar-benar terjadi
 *   (mis. Paid hanya sekali), jadi tidak ada de-duplikasi di sini.
 */
class ReceiptNotifier
{
    public function created(Reservation $reservation): void
    {
        $this->dispatch($reservation, 'created', fn () => new ReservationCreatedMail($reservation));
    }

    public function paid(Reservation $reservation): void
    {
        $this->dispatch($reservation, 'paid', fn () => new PaymentReceivedMail($reservation));
    }

    public function cancelled(Reservation $reservation): void
    {
        $this->dispatch($reservation, 'cancelled', fn () => new ReservationCancelledMail($reservation));
    }

    /**
     * @param  Closure(): ReservationMail  $make
     */
    private function dispatch(Reservation $reservation, string $kind, Closure $make): void
    {
        $reservationId = $reservation->id;

        try {
            DB::afterCommit(function () use ($reservationId, $kind, $make) {
                $this->deliver($reservationId, $kind, $make);
            });
        } catch (Throwable $e) {
            $this->logFailure($reservationId, $kind, $e);
        }
    }

    /**
     * @param  Closure(): ReservationMail  $make
     */
    private function deliver(string $reservationId, string $kind, Closure $make): void
    {
        try {
            $email = Reservation::query()->with('user:id,email')->find($reservationId)?->user?->email;

            if (! is_string($email) || $email === '') {
                return;
            }

            Mail::to($email)->send($make());
        } catch (Throwable $e) {
            $this->logFailure($reservationId, $kind, $e);
        }
    }

    private function logFailure(string $reservationId, string $kind, Throwable $e): void
    {
        Log::warning('Email struk gagal dikirim, alur booking/pembayaran tetap lanjut.', [
            'kind' => $kind,
            'reservation_id' => $reservationId,
            'exception' => $e::class,
            'message' => mb_substr($e->getMessage(), 0, 200),
        ]);
    }
}
