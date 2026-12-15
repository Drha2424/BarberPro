<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class EmailVerificationOtp extends Model
{
    use HasUuids;

    protected $fillable = [
        'email', 'user_id', 'code_hash', 'expires_at', 'attempts', 'last_sent_at', 'consumed_at',
    ];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'last_sent_at' => 'datetime',
        'consumed_at' => 'datetime',
        'attempts' => 'integer',
    ];
}
