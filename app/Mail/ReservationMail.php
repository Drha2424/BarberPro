<?php

namespace App\Mail;

use App\Models\Reservation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Dasar email struk/notifikasi reservasi (bahasa Indonesia).
 * ShouldQueue: ikut QUEUE_CONNECTION (sync = langsung, database = butuh queue worker).
 * Model dimuat ulang dari database saat dikirim, jadi isinya selalu data terbaru.
 */
abstract class ReservationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const STATUS_LABELS = [
        'Pending' => 'Menunggu konfirmasi',
        'Confirmed' => 'Dikonfirmasi',
        'Cancelled' => 'Dibatalkan',
        'Completed' => 'Selesai',
    ];

    public const PAYMENT_STATUS_LABELS = [
        'Pending' => 'Belum dibayar',
        'Paid' => 'Lunas',
        'Refunded' => 'Dikembalikan',
    ];

    public const PAYMENT_METHOD_LABELS = [
        'CASH' => 'Tunai di tempat',
        'QRIS' => 'QRIS',
    ];

    public function __construct(public Reservation $reservation) {}

    abstract protected function subjectLine(): string;

    abstract protected function viewName(): string;

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(view: $this->viewName(), with: $this->details());
    }

    /**
     * @return array<string, mixed>
     */
    protected function details(): array
    {
        $reservation = $this->reservation->loadMissing(['service', 'user']);
        $timezone = config('app.timezone');

        $date = Carbon::parse($reservation->booking_date->format('Y-m-d'), $timezone)->locale('id');
        $time = substr((string) $reservation->booking_time, 0, 5);

        return [
            'customerName' => $reservation->customer_name,
            'bookingCode' => $reservation->booking_code,
            'serviceName' => $reservation->service?->name ?? '-',
            'dateLabel' => $date->translatedFormat('l, j F Y'),
            'timeLabel' => $time.' WITA',
            'total' => 'Rp '.number_format((float) $reservation->total_price, 0, ',', '.'),
            'paymentMethod' => self::PAYMENT_METHOD_LABELS[$reservation->payment_method] ?? ($reservation->payment_method ?: '-'),
            'paymentStatus' => self::PAYMENT_STATUS_LABELS[$reservation->payment_status] ?? ($reservation->payment_status ?: '-'),
            'status' => self::STATUS_LABELS[$reservation->status] ?? ($reservation->status ?: '-'),
            'cancellationReason' => $reservation->cancellation_reason,
            'appName' => config('app.name'),
        ];
    }
}
