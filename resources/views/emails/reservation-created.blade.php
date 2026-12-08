@extends('emails.layout')
@section('title', 'Reservasi berhasil dibuat')
@section('heading', 'Reservasi berhasil dibuat')
@section('intro')
    <p style="margin:0;font-size:15px;line-height:1.5;">Terima kasih, reservasi Anda sudah kami terima. Simpan kode booking di bawah ini.</p>
@endsection
@section('outro')
    @if ($paymentStatus !== 'Lunas')
        <p style="margin:16px 0 0;font-size:14px;line-height:1.5;">Pembayaran belum diterima. Anda akan mendapat email lagi setelah pembayaran kami terima.</p>
    @endif
@endsection
