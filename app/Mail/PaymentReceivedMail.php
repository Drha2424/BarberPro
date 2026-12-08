<?php

namespace App\Mail;

class PaymentReceivedMail extends ReservationMail
{
    protected function subjectLine(): string
    {
        return 'Pembayaran reservasi '.$this->reservation->booking_code.' diterima';
    }

    protected function viewName(): string
    {
        return 'emails.payment-received';
    }
}
