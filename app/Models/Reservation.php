<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = ['Pending', 'Confirmed', 'Cancelled', 'Completed'];

    public const PAYMENT_STATUSES = ['Pending', 'Paid', 'Refunded'];

    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'booking_code',
        'customer_name',
        'customer_phone',
        'service_id',
        'booking_date',
        'booking_time',
        'notes',
        'payment_method',
        'total_price',
        'status',
        'payment_status',
        'cancellation_reason',
        'cancelled_at',
    ];

    protected $casts = [
        'booking_date' => 'date:Y-m-d',
        'total_price' => 'float',
        'cancelled_at' => 'datetime',
    ];

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    // Reservasi yang masih memakai slot (selain yang dibatalkan)
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->whereNull('status')->orWhere('status', '!=', 'Cancelled');
        });
    }
}
