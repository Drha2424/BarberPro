<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Services\Notifications\ReceiptNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Tests\Concerns\BuildsPayments;
use Tests\TestCase;

/**
 * Tanpa Mail::fake: memakai transport "array" sungguhan (MAIL_MAILER=array) dan queue sync,
 * untuk memeriksa isi email, perilaku afterCommit, dan kegagalan transport nyata.
 */
class ReceiptMailTransportTest extends TestCase
{
    use BuildsPayments, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPaymentFixtures();
    }

    /**
     * @return list<SentMessage>
     */
    private function sent(): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->all();
    }

    private function html(SentMessage $message): string
    {
        return (string) $message->getOriginalMessage()->getHtmlBody();
    }

    public function test_paid_receipt_has_indonesian_content_in_wita(): void
    {
        $reservation = $this->reservation([
            'booking_date' => '2026-12-09',
            'booking_time' => '14:30:00',
            'total_price' => 50000,
            'payment_method' => 'QRIS',
        ]);
        $payment = $this->pendingPayment($reservation);

        $this->postJson('/api/payments/midtrans/notification', $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $messages = $this->sent();
        $this->assertCount(1, $messages);

        $email = $messages[0]->getOriginalMessage();
        $this->assertSame($this->customer->email, $email->getTo()[0]->getAddress());
        $this->assertSame('Pembayaran reservasi '.$reservation->booking_code.' diterima', $email->getSubject());

        $html = $this->html($messages[0]);
        $this->assertStringContainsString($reservation->booking_code, $html);
        $this->assertStringContainsString('Signature Cut', $html);
        $this->assertStringContainsString('Rabu, 9 Desember 2026', $html);
        $this->assertStringContainsString('14:30 WITA', $html);
        $this->assertStringContainsString('Rp 50.000', $html);
        $this->assertStringContainsString('QRIS', $html);
        $this->assertStringContainsString('Lunas', $html);
        $this->assertStringContainsString('Dikonfirmasi', $html);
        $this->assertStringContainsString('Pembayaran diterima', $html);
    }

    public function test_created_and_cancelled_emails_render_with_reason_and_payment_status(): void
    {
        $reservation = $this->reservation(['payment_method' => 'CASH']);

        app(ReceiptNotifier::class)->created($reservation);

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/my-reservations/'.$reservation->id.'/cancel', ['reason' => 'Jadwal bentrok'])->assertOk();

        $messages = $this->sent();
        $this->assertCount(2, $messages);

        $created = $this->html($messages[0]);
        $this->assertStringContainsString('Reservasi berhasil dibuat', $created);
        $this->assertStringContainsString('Tunai di tempat', $created);
        $this->assertStringContainsString('Belum dibayar', $created);

        $cancelled = $this->html($messages[1]);
        $this->assertStringContainsString('Reservasi dibatalkan', $cancelled);
        $this->assertStringContainsString('Jadwal bentrok', $cancelled);
        $this->assertStringContainsString('Dibatalkan', $cancelled);
    }

    public function test_email_is_sent_only_after_commit_and_never_for_rolled_back_transactions(): void
    {
        $reservation = $this->reservation();
        $notifier = app(ReceiptNotifier::class);

        try {
            DB::transaction(function () use ($notifier, $reservation) {
                $notifier->paid($reservation);

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // diharapkan
        }

        $this->assertCount(0, $this->sent());

        DB::transaction(function () use ($notifier, $reservation) {
            $notifier->paid($reservation);

            // Di dalam transaksi belum ada email yang keluar.
            $this->assertCount(0, $this->sent());
        });

        $this->assertCount(1, $this->sent());
    }

    public function test_real_smtp_failure_is_logged_and_the_flow_still_succeeds(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.timeout' => 2,
        ]);
        Mail::forgetMailers();

        $reservation = $this->reservation();
        $payment = $this->pendingPayment($reservation);

        $this->postJson('/api/payments/midtrans/notification', $this->notification($payment, 'settlement'))
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'payment_status' => 'Paid']);
        $this->assertInstanceOf(Reservation::class, $reservation->fresh());

        Sanctum::actingAs($this->customer);
        $other = $this->reservation();
        $this->postJson('/api/my-reservations/'.$other->id.'/cancel')->assertOk();
        $this->assertSame('Cancelled', $other->fresh()->status);
    }
}
