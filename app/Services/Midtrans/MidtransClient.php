<?php

namespace App\Services\Midtrans;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Klien tipis Midtrans Core API.
 *
 * - POST {base}/v2/charge
 * - GET  {base}/v2/{order_id}/status
 *
 * Basic auth: username = server key, password kosong.
 */
class MidtransClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.midtrans.server_key'));
    }

    public function baseUrl(): string
    {
        return config('services.midtrans.is_production')
            ? rtrim((string) config('services.midtrans.production_url'), '/')
            : rtrim((string) config('services.midtrans.sandbox_url'), '/');
    }

    /**
     * Kunci untuk memverifikasi signature_key notifikasi. Midtrans menyebutnya
     * Signature Secret Key; untuk akun lama nilainya sama dengan server key.
     */
    public function signatureSecret(): string
    {
        $secret = (string) config('services.midtrans.signature_key');

        return $secret !== '' ? $secret : (string) config('services.midtrans.server_key');
    }

    /**
     * signature_key = SHA512(order_id + status_code + gross_amount + signature secret),
     * memakai string persis seperti yang dikirim Midtrans (misalnya "50000.00").
     */
    public function signature(string $orderId, string $statusCode, string $grossAmount): string
    {
        return hash('sha512', $orderId.$statusCode.$grossAmount.$this->signatureSecret());
    }

    public function verifySignature(string $orderId, string $statusCode, string $grossAmount, string $signature): bool
    {
        if (! $this->isConfigured() || $this->signatureSecret() === '') {
            return false;
        }

        return hash_equals($this->signature($orderId, $statusCode, $grossAmount), strtolower($signature));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function charge(array $payload): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post($this->baseUrl().'/v2/charge', $payload));
        $body = $this->decode($response);
        $statusCode = isset($body['status_code']) ? (string) $body['status_code'] : null;

        if (! $response->successful() || $statusCode !== '201') {
            throw new MidtransException(
                'Gagal membuat transaksi QRIS di Midtrans.',
                $statusCode ?? (string) $response->status(),
                $this->safeMessage($body),
            );
        }

        return $body;
    }

    /**
     * POST {base}/v2/{order_id}/cancel. Berlaku untuk transaksi QRIS berstatus pending.
     * Sukses = status_code "200" dan transaction_status "cancel". Selain itu
     * (mis. 412 "Merchant cannot modify the status of the transaction") dilempar.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $orderId): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post(
            $this->baseUrl().'/v2/'.rawurlencode($orderId).'/cancel'
        ));
        $body = $this->decode($response);
        $statusCode = isset($body['status_code']) ? (string) $body['status_code'] : null;

        if (! $response->successful() || $statusCode !== '200' || ($body['transaction_status'] ?? null) !== 'cancel') {
            throw new MidtransException(
                'Gagal membatalkan transaksi QRIS di Midtrans.',
                $statusCode ?? (string) $response->status(),
                $this->safeMessage($body),
            );
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $orderId): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get(
            $this->baseUrl().'/v2/'.rawurlencode($orderId).'/status'
        ));
        $body = $this->decode($response);

        if (! $response->successful() || ! isset($body['transaction_status'])) {
            throw new MidtransException(
                'Gagal mengambil status transaksi dari Midtrans.',
                isset($body['status_code']) ? (string) $body['status_code'] : (string) $response->status(),
                $this->safeMessage($body),
            );
        }

        return $body;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        if (! $this->isConfigured()) {
            throw new MidtransException('Midtrans belum dikonfigurasi di server.');
        }

        $http = Http::acceptJson()
            ->asJson()
            ->withBasicAuth((string) config('services.midtrans.server_key'), '')
            ->timeout((int) config('services.midtrans.timeout', 15));

        try {
            return $call($http);
        } catch (ConnectionException) {
            throw new MidtransException('Tidak dapat terhubung ke Midtrans.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $body = $response->json();

        return is_array($body) ? $body : [];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function safeMessage(array $body): ?string
    {
        $message = $body['status_message'] ?? null;

        if (! is_string($message)) {
            return null;
        }

        foreach ([config('services.midtrans.server_key'), config('services.midtrans.signature_key')] as $secret) {
            if (is_string($secret) && $secret !== '') {
                $message = str_replace($secret, '[redacted]', $message);
            }
        }

        return mb_substr($message, 0, 255);
    }
}
