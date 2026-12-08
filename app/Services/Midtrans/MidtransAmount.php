<?php

namespace App\Services\Midtrans;

final class MidtransAmount
{
    /**
     * Bandingkan gross_amount dari Midtrans (string, misalnya "50000.00")
     * dengan nominal rupiah bulat yang tersimpan.
     */
    public static function matches(string $gross, int $expected): bool
    {
        if (preg_match('/^\d+(\.\d{1,2})?$/', $gross) !== 1) {
            return false;
        }

        return (int) round(((float) $gross) * 100) === $expected * 100;
    }
}
