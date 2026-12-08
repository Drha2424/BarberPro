@extends('emails.layout')
@section('title', 'Reservasi dibatalkan')
@section('heading', 'Reservasi dibatalkan')
@section('intro')
    <p style="margin:0;font-size:15px;line-height:1.5;">Reservasi Anda sudah dibatalkan. Slot jadwal tersebut dilepas kembali.</p>
    @if ($cancellationReason)
        <p style="margin:12px 0 0;font-size:14px;line-height:1.5;">Alasan: {{ $cancellationReason }}</p>
    @endif
@endsection
@section('outro')
    <p style="margin:16px 0 0;font-size:14px;line-height:1.5;">Jika Anda sudah terlanjur membayar dan merasa ada kekeliruan, hubungi admin dengan menyebutkan kode booking.</p>
@endsection
