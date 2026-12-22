<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationOtpMail;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class BrevoApiTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'brevo',
            'mail.from.address' => 'barberpro@example.com',
            'mail.from.name' => 'BarberPro',
            'services.brevo.api_key' => 'test-brevo-key',
            'services.brevo.timeout' => 10,
        ]);

        Mail::purge('brevo');
    }

    public function test_otp_mailable_is_sent_through_brevo_https_api(): void
    {
        Http::fake([
            'api.brevo.com/*' => Http::response(['messageId' => '<abc@brevo>'], 201),
        ]);

        Mail::to('pelanggan@example.com')->send(new EmailVerificationOtpMail('Budi', '123456', 10));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->method() === 'POST'
                && $request->hasHeader('api-key', 'test-brevo-key')
                && $request->hasHeader('accept', 'application/json')
                && ($data['sender']['email'] ?? null) === 'barberpro@example.com'
                && ($data['sender']['name'] ?? null) === 'BarberPro'
                && ($data['to'] ?? null) === [['email' => 'pelanggan@example.com']]
                && ($data['subject'] ?? null) === 'Kode verifikasi email '.config('app.name')
                && str_contains((string) ($data['htmlContent'] ?? ''), '123456')
                && ! array_key_exists('bcc', $data);
        });
    }

    public function test_cc_bcc_reply_to_text_and_attachment_are_mapped(): void
    {
        Http::fake([
            'api.brevo.com/*' => Http::response(['messageId' => '<abc@brevo>'], 201),
        ]);

        $email = (new Email)
            ->from('BarberPro <barberpro@example.com>')
            ->to('Satu <satu@example.com>')
            ->cc('cc@example.com')
            ->bcc('rahasia@example.com')
            ->replyTo('balas@example.com')
            ->subject('Nota')
            ->text('Isi teks')
            ->html('<p>Isi HTML</p>')
            ->attach('PDFDATA', 'nota.pdf', 'application/pdf');

        Mail::mailer('brevo')->getSymfonyTransport()->send($email);

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return ($data['to'] ?? null) === [['email' => 'satu@example.com', 'name' => 'Satu']]
                && ($data['cc'] ?? null) === [['email' => 'cc@example.com']]
                && ($data['bcc'] ?? null) === [['email' => 'rahasia@example.com']]
                && ($data['replyTo'] ?? null) === ['email' => 'balas@example.com']
                && ($data['textContent'] ?? null) === 'Isi teks'
                && ($data['htmlContent'] ?? null) === '<p>Isi HTML</p>'
                && ($data['attachment'] ?? null) === [['name' => 'nota.pdf', 'content' => base64_encode('PDFDATA')]];
        });
    }

    public function test_non_2xx_response_throws_transport_exception_without_exposing_key(): void
    {
        Http::fake([
            'api.brevo.com/*' => Http::response(['code' => 'unauthorized', 'message' => 'Key not found'], 401),
        ]);

        try {
            Mail::to('pelanggan@example.com')->send(new EmailVerificationOtpMail('Budi', '123456', 10));
            $this->fail('TransportException diharapkan.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
            $this->assertStringContainsString('Key not found', $e->getMessage());
            $this->assertStringNotContainsString('test-brevo-key', $e->getMessage());
        }
    }

    public function test_missing_api_key_throws_transport_exception_without_calling_brevo(): void
    {
        Http::fake();
        config(['services.brevo.api_key' => '']);
        Mail::purge('brevo');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('BREVO_API_KEY');

        Mail::to('pelanggan@example.com')->send(new EmailVerificationOtpMail('Budi', '123456', 10));
    }
}
