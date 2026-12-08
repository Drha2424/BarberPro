<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasUuids;

    /** Status transaksi Midtrans yang menandakan dana diterima. */
    public const SUCCESS_STATUSES = ['settlement', 'capture'];

    /** Status akhir yang gagal: reservasi tetap belum dibayar. */
    public const FAILED_STATUSES = ['expire', 'cancel', 'deny', 'failure'];

    /** Cancel ke Midtrans gagal/tidak terjawab saat reservasi dibatalkan; QR menunggu expire atau notifikasi. */
    public const CANCEL_REQUESTED = 'cancel_requested';

    public const REFUND_STATUSES = ['refund', 'partial_refund'];

    protected $fillable = [
        'reservation_id',
        'provider',
        'order_id',
        'transaction_id',
        'payment_type',
        'acquirer',
        'gross_amount',
        'currency',
        'transaction_status',
        'fraud_status',
        'status_code',
        'qr_string',
        'qr_url',
        'expiry_time',
        'paid_at',
        'raw_response',
        'last_notification',
        'last_notified_at',
    ];

    protected $casts = [
        'gross_amount' => 'decimal:2',
        'expiry_time' => 'datetime',
        'paid_at' => 'datetime',
        'last_notified_at' => 'datetime',
        'raw_response' => 'array',
        'last_notification' => 'array',
    ];

    protected $hidden = ['raw_response', 'last_notification'];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function isPaid(): bool
    {
        return $this->paid_at !== null;
    }

    public function isPending(): bool
    {
        return $this->transaction_status === 'pending' && ! $this->isPaid();
    }

    public function isExpired(): bool
    {
        if ($this->transaction_status === 'expire') {
            return true;
        }

        return $this->isPending() && $this->expiry_time !== null && $this->expiry_time->isPast();
    }

    /** Nominal dalam rupiah bulat (IDR tidak memakai sen). */
    public function amount(): int
    {
        return (int) round((float) $this->gross_amount);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        $timezone = config('app.timezone');

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'transaction_id' => $this->transaction_id,
            'payment_type' => $this->payment_type,
            'acquirer' => $this->acquirer,
            'amount' => $this->amount(),
            'currency' => $this->currency,
            'transaction_status' => $this->transaction_status,
            'is_paid' => $this->isPaid(),
            'is_expired' => $this->isExpired(),
            'qr_string' => $this->qr_string,
            'qr_url' => $this->qr_url,
            'expiry_time' => $this->expiry_time?->copy()->setTimezone($timezone)->toIso8601String(),
            'paid_at' => $this->paid_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'created_at' => $this->created_at?->copy()->setTimezone($timezone)->toIso8601String(),
        ];
    }
}
