<?php

namespace App\Http\Requests\Admin;

use App\Models\Reservation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in(Reservation::STATUSES)],
            'payment_status' => ['sometimes', 'string', Rule::in(Reservation::PAYMENT_STATUSES)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $reservation = Reservation::find($this->route('id'));

            if (! $reservation) {
                return;
            }

            $this->validateCompletion($validator, $reservation);
            $this->validatePaymentConfirmation($validator, $reservation);
        });
    }

    /**
     * Selesai hanya boleh setelah pembayaran sudah Paid. Tidak boleh digabung
     * dengan konfirmasi bayar pada request yang sama.
     */
    private function validateCompletion(Validator $validator, Reservation $reservation): void
    {
        if ($this->input('status') !== 'Completed') {
            return;
        }

        if ($reservation->payment_status !== 'Paid') {
            $validator->errors()->add(
                'status',
                'Reservasi hanya bisa diselesaikan setelah pembayaran berstatus Paid.'
            );
        }

        if ($this->exists('payment_status') && $this->input('payment_status') !== 'Paid') {
            $validator->errors()->add(
                'status',
                'Reservasi hanya bisa diselesaikan setelah pembayaran berstatus Paid.'
            );
        }
    }

    /**
     * Konfirmasi bayar ({payment_status: Paid}) hanya untuk reservasi yang
     * masih terbuka dan belum dibayar. Status tidak diubah menjadi Completed.
     */
    private function validatePaymentConfirmation(Validator $validator, Reservation $reservation): void
    {
        if ($this->input('payment_status') !== 'Paid' || $reservation->payment_status === 'Paid') {
            return;
        }

        $open = in_array($reservation->status, ['Pending', 'Confirmed'], true);

        if ($reservation->payment_status !== 'Pending' || ! $open) {
            $validator->errors()->add(
                'payment_status',
                'Pembayaran hanya bisa dikonfirmasi pada reservasi yang masih Pending atau Confirmed dan belum dibayar.'
            );
        }

        if ($this->input('status') === 'Completed') {
            $validator->errors()->add(
                'status',
                'Konfirmasi pembayaran dan penyelesaian reservasi harus dilakukan terpisah.'
            );
        }
    }
}
