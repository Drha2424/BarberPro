<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationOtpMail;
use App\Models\EmailVerificationOtp;
use App\Models\Service;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailOtpVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /**
     * @return array<string, string>
     */
    private function registration(string $email = 'baru@example.com'): array
    {
        return [
            'name' => 'Budi Baru',
            'email' => $email,
            'phone' => '081234567890',
            'password' => 'Rahasia123',
        ];
    }

    /**
     * Tanpa Mail::fake: mailer SMTP sungguhan ke port tertutup, sehingga kirim benar-benar gagal.
     */
    private function breakMailTransport(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.timeout' => 2,
        ]);
        // Lepas Mail::fake dari setUp supaya transport SMTP sungguhan dipakai.
        Mail::swap(new MailManager(app()));
    }

    private function lastOtpFor(string $email): string
    {
        $code = null;

        Mail::assertSent(EmailVerificationOtpMail::class, function (EmailVerificationOtpMail $mail) use ($email, &$code) {
            if ($mail->hasTo($email)) {
                $code = $mail->code;
            }

            return true;
        });

        $this->assertNotNull($code, 'Tidak ada email OTP untuk '.$email);

        return $code;
    }

    private function sentCount(string $email): int
    {
        return Mail::sent(EmailVerificationOtpMail::class, fn (EmailVerificationOtpMail $m) => $m->hasTo($email))->count();
    }

    private function wrongCode(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    public function test_register_creates_unverified_user_sends_hashed_otp_and_returns_no_token(): void
    {
        $response = $this->postJson('/api/register', $this->registration('Budi@Example.COM'));

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.verification_required', true)
            ->assertJsonPath('data.otp_sent', true)
            ->assertJsonPath('data.otp_expires_in', 600)
            ->assertJsonPath('data.resend_available_in', 60)
            ->assertJsonMissingPath('data.token');

        $user = User::where('email', 'budi@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertSame(0, $user->tokens()->count());

        $code = $this->lastOtpFor('budi@example.com');
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);

        $row = EmailVerificationOtp::where('email', 'budi@example.com')->firstOrFail();
        $this->assertNotSame($code, $row->code_hash);
        $this->assertTrue(Hash::check($code, $row->code_hash));
        $this->assertEqualsWithDelta(600, $row->last_sent_at->diffInSeconds($row->expires_at), 2);
    }

    public function test_verify_success_sets_verified_at_and_returns_token_then_login_works(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated();
        $code = $this->lastOtpFor('baru@example.com');

        $response = $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $code]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonStructure(['data' => ['token', 'user']]);

        $this->assertNotNull(User::where('email', 'baru@example.com')->value('email_verified_at'));

        $this->withToken($response->json('data.token'))->getJson('/api/me')->assertOk();

        $this->postJson('/api/login', ['email' => 'baru@example.com', 'password' => 'Rahasia123'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);

        // Kode hanya bisa dipakai sekali.
        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $code])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_INVALID');
    }

    public function test_wrong_code_is_rejected_and_reports_remaining_attempts(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated();
        $code = $this->lastOtpFor('baru@example.com');

        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $this->wrongCode($code)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_INVALID')
            ->assertJsonPath('attempts_remaining', 4);

        $this->assertNull(User::where('email', 'baru@example.com')->value('email_verified_at'));
    }

    public function test_invalid_otp_format_is_validation_error(): void
    {
        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => '12ab'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['otp']);
    }

    public function test_unknown_email_verify_returns_same_invalid_error(): void
    {
        $this->postJson('/api/email/verify-otp', ['email' => 'tidakada@example.com', 'otp' => '123456'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_INVALID')
            ->assertJsonMissingPath('attempts_remaining');
    }

    public function test_expired_code_is_rejected(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated();
        $code = $this->lastOtpFor('baru@example.com');

        $this->travel(10)->minutes();
        $this->travel(1)->seconds();

        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $code])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_EXPIRED');

        $this->assertNull(User::where('email', 'baru@example.com')->value('email_verified_at'));
    }

    public function test_code_still_valid_just_before_ten_minutes(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated();
        $code = $this->lastOtpFor('baru@example.com');

        $this->travel(9)->minutes();

        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $code])->assertOk();
    }

    public function test_five_wrong_attempts_invalidate_code_even_if_correct_afterwards(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated();
        $code = $this->lastOtpFor('baru@example.com');
        $wrong = $this->wrongCode($code);

        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $wrong])
                ->assertStatus(422)
                ->assertJsonPath('code', 'OTP_INVALID')
                ->assertJsonPath('attempts_remaining', 5 - $i);
        }

        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $wrong])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_ATTEMPTS_EXCEEDED');

        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $code])
            ->assertStatus(422)
            ->assertJsonPath('code', 'OTP_ATTEMPTS_EXCEEDED');

        $this->assertNull(User::where('email', 'baru@example.com')->value('email_verified_at'));

        // Kode baru setelah batas tercapai bisa dipakai.
        $this->travel(61)->seconds();
        $this->postJson('/api/email/resend-otp', ['email' => 'baru@example.com'])->assertOk();
        $new = $this->lastOtpFor('baru@example.com');
        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $new])->assertOk();
    }

    public function test_resend_cooldown_returns_429_then_ok_after_60_seconds(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated();

        $this->travel(30)->seconds();

        $this->postJson('/api/email/resend-otp', ['email' => 'baru@example.com'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'OTP_RESEND_COOLDOWN')
            ->assertJsonPath('retry_after', 30)
            ->assertHeader('Retry-After', '30');

        $this->assertSame(1, $this->sentCount('baru@example.com'));

        $this->travel(30)->seconds();

        $this->postJson('/api/email/resend-otp', ['email' => 'baru@example.com'])
            ->assertOk()
            ->assertJsonPath('data.resend_available_in', 60);

        $this->assertSame(2, $this->sentCount('baru@example.com'));
    }

    public function test_old_code_is_invalid_after_resend(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated();
        $old = $this->lastOtpFor('baru@example.com');

        $this->travel(61)->seconds();
        $this->postJson('/api/email/resend-otp', ['email' => 'baru@example.com'])->assertOk();

        $codes = Mail::sent(EmailVerificationOtpMail::class)->map(fn ($m) => $m->code)->values();
        $new = $codes->last();

        if ($new !== $old) {
            $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $old])
                ->assertStatus(422)
                ->assertJsonPath('code', 'OTP_INVALID');
        }

        $this->postJson('/api/email/verify-otp', ['email' => 'baru@example.com', 'otp' => $new])->assertOk();
    }

    public function test_resend_response_is_identical_for_unknown_and_verified_emails_including_cooldown(): void
    {
        User::factory()->create(['email' => 'sudah@example.com']);

        $unknown = $this->postJson('/api/email/resend-otp', ['email' => 'hantu@example.com'])->assertOk();
        $verified = $this->postJson('/api/email/resend-otp', ['email' => 'sudah@example.com'])->assertOk();

        $this->assertSame($unknown->json('message'), $verified->json('message'));
        $this->assertSame(array_keys($unknown->json('data')), array_keys($verified->json('data')));
        Mail::assertNothingSent();

        $this->postJson('/api/email/resend-otp', ['email' => 'hantu@example.com'])
            ->assertStatus(429)->assertJsonPath('code', 'OTP_RESEND_COOLDOWN');
        $this->postJson('/api/email/resend-otp', ['email' => 'sudah@example.com'])
            ->assertStatus(429)->assertJsonPath('code', 'OTP_RESEND_COOLDOWN');
    }

    public function test_login_unverified_with_correct_password_returns_403_without_token_and_sends_otp(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'lama@example.com']);

        $response = $this->postJson('/api/login', ['email' => 'lama@example.com', 'password' => 'password']);

        $response->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED')
            ->assertJsonPath('email', 'lama@example.com')
            ->assertJsonPath('otp_sent', true)
            ->assertJsonMissingPath('data.token');

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $this->sentCount('lama@example.com'));
    }

    public function test_login_unverified_with_wrong_password_returns_401_and_sends_nothing(): void
    {
        User::factory()->unverified()->create(['email' => 'lama@example.com']);

        $this->postJson('/api/login', ['email' => 'lama@example.com', 'password' => 'salah-sekali'])
            ->assertStatus(401)
            ->assertJsonMissingPath('code');

        Mail::assertNothingSent();
    }

    public function test_legacy_user_login_flow_then_verify_then_login_ok(): void
    {
        User::factory()->unverified()->create(['email' => 'legacy@example.com']);

        $this->postJson('/api/login', ['email' => 'legacy@example.com', 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        // Login lagi dalam cooldown: tetap 403, tidak kirim kode baru.
        $this->postJson('/api/login', ['email' => 'legacy@example.com', 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('otp_sent', false)
            ->assertJsonPath('otp_cooldown', true);
        $this->assertSame(1, $this->sentCount('legacy@example.com'));

        $code = $this->lastOtpFor('legacy@example.com');

        $this->postJson('/api/email/verify-otp', ['email' => 'legacy@example.com', 'otp' => $code])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);

        $this->postJson('/api/login', ['email' => 'legacy@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_unverified_admin_must_also_verify(): void
    {
        $admin = User::factory()->admin()->unverified()->create(['email' => 'adminlama@example.com']);

        $this->postJson('/api/login', ['email' => 'adminlama@example.com', 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
    }

    public function test_booking_and_other_customer_endpoints_blocked_for_existing_token_of_unverified_user(): void
    {
        $user = User::factory()->unverified()->create();
        $service = Service::query()->create(['name' => 'Cut', 'price' => 50000, 'duration_minutes' => 30, 'is_active' => true]);
        TimeSlot::query()->create(['slot_time' => '10:00:00', 'capacity' => 2, 'is_active' => true]);
        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)->postJson('/api/reservations', [
            'service_id' => $service->id,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_time' => '10:00',
            'payment_method' => 'CASH',
        ])->assertStatus(403)->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        $this->assertSame(0, DB::table('reservations')->count());

        $this->withToken($token)->getJson('/api/my-reservations')
            ->assertStatus(403)->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        // /me dan /logout tetap boleh.
        $this->withToken($token)->getJson('/api/me')->assertOk();
    }

    public function test_verified_user_can_book(): void
    {
        $user = User::factory()->create();
        $service = Service::query()->create(['name' => 'Cut', 'price' => 50000, 'duration_minutes' => 30, 'is_active' => true]);
        TimeSlot::query()->create(['slot_time' => '10:00:00', 'capacity' => 2, 'is_active' => true]);

        Sanctum::actingAs($user);
        $this->postJson('/api/reservations', [
            'service_id' => $service->id,
            'booking_date' => now()->addDay()->toDateString(),
            'booking_time' => '10:00',
            'payment_method' => 'CASH',
        ])->assertCreated();
    }

    public function test_mail_failure_on_register_does_not_return_500(): void
    {
        $this->breakMailTransport();

        $this->postJson('/api/register', $this->registration())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.otp_sent', false);

        $this->assertDatabaseHas('users', ['email' => 'baru@example.com']);
    }

    public function test_mail_failure_on_login_and_resend_does_not_return_500(): void
    {
        User::factory()->unverified()->create(['email' => 'lama@example.com']);
        $this->breakMailTransport();

        $this->postJson('/api/login', ['email' => 'lama@example.com', 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED')
            ->assertJsonPath('otp_sent', false);

        $this->travel(61)->seconds();

        $this->postJson('/api/email/resend-otp', ['email' => 'lama@example.com'])->assertOk();
    }

    public function test_verify_route_is_throttled_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/email/verify-otp', ['email' => 'x@example.com', 'otp' => '123456'])->assertStatus(422);
        }

        $this->postJson('/api/email/verify-otp', ['email' => 'x@example.com', 'otp' => '123456'])->assertStatus(429);
    }
}
