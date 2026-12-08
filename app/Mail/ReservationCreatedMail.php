<?php

namespace App\Mail;

class ReservationCreatedMail extends ReservationMail
{
    protected function subjectLine(): string
    {
        return 'Reservasi '.$this->reservation->booking_code.' berhasil dibuat';
    }

    protected function viewName(): string
    {
        return 'emails.reservation-created';
    }
}
