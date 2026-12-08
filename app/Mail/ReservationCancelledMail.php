<?php

namespace App\Mail;

class ReservationCancelledMail extends ReservationMail
{
    protected function subjectLine(): string
    {
        return 'Reservasi '.$this->reservation->booking_code.' dibatalkan';
    }

    protected function viewName(): string
    {
        return 'emails.reservation-cancelled';
    }
}
