<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Mengirim email lewat Brevo Transactional Email API (HTTPS, port 443).
 *
 * Dipakai di Railway paket Free/Trial/Hobby yang memblokir SMTP keluar
 * (port 25/465/587), sehingga koneksi ke smtp-relay.brevo.com:587 timeout.
 * Aktifkan dengan MAIL_MAILER=brevo dan BREVO_API_KEY di environment.
 * API key tidak pernah ditulis ke log atau pesan error.
 */
class BrevoApiTransport extends AbstractTransport
{
    public const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';

    public function __construct(
        private readonly ?string $apiKey,
        private readonly int $timeout = 10,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $apiKey = trim((string) $this->apiKey);

        if ($apiKey === '') {
            throw new TransportException('Brevo API key belum diatur (BREVO_API_KEY kosong).');
        }

        $payload = $this->buildPayload($message);

        try {
            $response = Http::withHeaders([
                'api-key' => $apiKey,
                'accept' => 'application/json',
            ])
                ->asJson()
                ->timeout(max(1, $this->timeout))
                ->connectTimeout(5)
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException $e) {
            throw new TransportException('Tidak dapat terhubung ke Brevo API: '.mb_substr($e->getMessage(), 0, 200));
        }

        if (! $response->successful()) {
            $detail = $response->json('message') ?? $response->json('code') ?? '';
            $detail = is_string($detail) ? mb_substr($detail, 0, 200) : '';

            throw new TransportException(
                'Brevo API menolak email (HTTP '.$response->status().')'.($detail !== '' ? ': '.$detail : '.')
            );
        }

        $messageId = $response->json('messageId');
        if (is_string($messageId) && $messageId !== '') {
            $message->setMessageId($messageId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(SentMessage $message): array
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());

        $from = $email->getFrom()[0] ?? null;
        $sender = $from !== null
            ? $this->formatAddress($from)
            : array_filter([
                'email' => (string) config('mail.from.address'),
                'name' => (string) config('mail.from.name'),
            ], static fn (string $v): bool => $v !== '');

        // Penerima diambil dari envelope supaya BCC tidak bocor ke header,
        // tetapi tetap dikirim sebagai bcc ke Brevo.
        $envelope = $message->getEnvelope();
        $headerRecipients = array_merge($email->getTo(), $email->getCc());
        $headerKeys = array_map(static fn (Address $a): string => strtolower($a->getAddress()), $headerRecipients);

        $to = $email->getTo();
        $bcc = $email->getBcc();
        foreach ($envelope->getRecipients() as $recipient) {
            if (! in_array(strtolower($recipient->getAddress()), $headerKeys, true)
                && ! in_array(strtolower($recipient->getAddress()), array_map(static fn (Address $a): string => strtolower($a->getAddress()), $bcc), true)) {
                $bcc[] = $recipient;
            }
        }

        $payload = [
            'sender' => $sender,
            'to' => array_map($this->formatAddress(...), $to),
            'subject' => $email->getSubject() ?? '',
        ];

        if ($email->getCc() !== []) {
            $payload['cc'] = array_map($this->formatAddress(...), $email->getCc());
        }

        if ($bcc !== []) {
            $payload['bcc'] = array_map($this->formatAddress(...), $bcc);
        }

        if ($email->getReplyTo() !== []) {
            $payload['replyTo'] = $this->formatAddress($email->getReplyTo()[0]);
        }

        $html = $this->bodyToString($email->getHtmlBody());
        $text = $this->bodyToString($email->getTextBody());

        if ($html !== '') {
            $payload['htmlContent'] = $html;
        }

        if ($text !== '') {
            $payload['textContent'] = $text;
        }

        if ($html === '' && $text === '') {
            // Brevo mewajibkan htmlContent atau textContent.
            $payload['textContent'] = ' ';
        }

        $attachments = [];
        foreach ($email->getAttachments() as $part) {
            if (! $part instanceof DataPart) {
                continue;
            }

            $disposition = $part->getPreparedHeaders()->getHeaderBody('Content-Disposition');
            if ($disposition === 'inline') {
                // Gambar inline (cid) tidak didukung lewat field attachment Brevo; lewati.
                continue;
            }

            $attachments[] = [
                'name' => $part->getFilename() ?: 'attachment',
                'content' => base64_encode($part->getBody()),
            ];
        }

        if ($attachments !== []) {
            $payload['attachment'] = $attachments;
        }

        return $payload;
    }

    /**
     * @return array{email: string, name?: string}
     */
    private function formatAddress(Address $address): array
    {
        $formatted = ['email' => $address->getAddress()];

        if (trim($address->getName()) !== '') {
            $formatted['name'] = $address->getName();
        }

        return $formatted;
    }

    private function bodyToString(mixed $body): string
    {
        if ($body === null) {
            return '';
        }

        if (is_resource($body)) {
            return (string) stream_get_contents($body);
        }

        return (string) $body;
    }

    public function __toString(): string
    {
        return 'brevo+api://api.brevo.com';
    }
}
