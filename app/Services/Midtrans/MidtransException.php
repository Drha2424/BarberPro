<?php

namespace App\Services\Midtrans;

use RuntimeException;

/**
 * Kegagalan memanggil Midtrans. Pesan aman ditampilkan: tidak pernah memuat
 * server key atau header Authorization.
 */
class MidtransException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $gatewayStatusCode = null,
        public readonly ?string $gatewayMessage = null,
    ) {
        parent::__construct($message);
    }
}
