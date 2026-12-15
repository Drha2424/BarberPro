<?php

namespace App\Services\Auth;

use App\Mail\EmailVerificationOtpMail;
use App\Models\EmailVerificationOtp;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * OTP verifikasi email.
 *
 * - Kode 6 digit dari random_int, disimpan sebagai hash bcrypt (Hash::make / Hash::check).
 * - Kode baru membatalkan kode lama (baris yang sama ditimpa, attempts direset).
 * - Penerbitan dan pengecekan berjalan dalam transaksi dengan lockForUpdate pada baris
 *   email_verification_otps, sehingga request paralel tidak bisa melewati cooldown
 *   atau batas percobaan.
 * - Email dikirim setelah commit; kegagalan kirim ditangkap dan dicatat, tidak pernah 500.
 */
class EmailOtpService
{
    public const SENT = 'sent';

    public const COOLDOWN = 'cooldown';

    public const VERIFIED = 'verified';

    public const INVALID = 'invalid';

    public const EXPIRED = 'expired';

    public const ATTEMPTS_EXCEEDED = 'attempts_exceeded';

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public function expiresInSeconds(): int
    {
        return max(1, (int) config('otp.expires_minutes', 10)) * 60;
    }

    public function cooldownSeconds(): int
    {
        return max(0, (int) config('otp.resend_cooldown_seconds', 60));
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('otp.max_attempts', 5));
    }

    /**
     * Buat kode baru untuk user yang belum terverifikasi dan kirim setelah commit.
     *
     * @param  bool  $respectCooldown  false untuk registrasi (kiriman pertama).
     * @return array{status: string, otp_sent: bool|null, retry_after: int, expires_in: int}
     */
    public function issueForUser(User $user, bool $respectCooldown = true): array
    {
        $result = $this->issue(self::normalizeEmail((string) $user->email), $respectCooldown);

        if ($result['mail'] !== null) {
            $result['otp_sent'] = $this->deliver($result['mail']);
        }

        unset($result['mail']);

        return $result;
    }

    /**
     * Kirim ulang berdasarkan email saja (endpoint publik).
     * Hasil internal tidak dibocorkan ke pemanggil: respons selalu sama.
     */
    /**
     * @return array{status: string, retry_after: int}
     */
    public function resendByEmail(string $email): array
    {
        $result = $this->issue(self::normalizeEmail($email), true);

        if ($result['mail'] !== null) {
            $this->deliver($result['mail']);
        }

        return ['status' => $result['status'], 'retry_after' => $result['retry_after']];
    }

    /**
     * @return array{status: string, otp_sent: bool|null, retry_after: int, expires_in: int, mail: array{email: string, name: string, code: string}|null}
     */
    private function issue(string $email, bool $respectCooldown): array
    {
        $attempt = 0;

        while (true) {
            try {
                return DB::transaction(function () use ($email, $respectCooldown) {
                    $user = $this->findUser($email);
                    $row = $this->lockRow($email, $user);
                    $now = now();

                    if ($respectCooldown && $row->last_sent_at !== null) {
                        $elapsed = $row->last_sent_at->diffInSeconds($now, false);
                        $remaining = $this->cooldownSeconds() - (int) floor(max(0, $elapsed));

                        if ($elapsed >= 0 && $remaining > 0) {
                            return [
                                'status' => self::COOLDOWN,
                                'otp_sent' => null,
                                'retry_after' => $remaining,
                                'expires_in' => $this->expiresInSeconds(),
                                'mail' => null,
                            ];
                        }
                    }

                    $mail = null;

                    if ($user !== null && $user->email_verified_at === null) {
                        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

                        $row->forceFill([
                            'user_id' => $user->id,
                            'code_hash' => Hash::make($code),
                            'expires_at' => $now->copy()->addSeconds($this->expiresInSeconds()),
                            'attempts' => 0,
                            'consumed_at' => null,
                        ]);

                        $mail = ['email' => (string) $user->email, 'name' => (string) $user->name, 'code' => $code];
                    } else {
                        // Email tidak terdaftar atau sudah terverifikasi: tidak ada kode/email,
                        // tetapi last_sent_at tetap dicatat agar cooldown berperilaku sama.
                        $row->forceFill([
                            'user_id' => $user?->id,
                            'code_hash' => null,
                            'expires_at' => null,
                            'attempts' => 0,
                        ]);
                    }

                    $row->forceFill(['last_sent_at' => $now])->save();

                    return [
                        'status' => self::SENT,
                        'otp_sent' => null,
                        'retry_after' => $this->cooldownSeconds(),
                        'expires_in' => $this->expiresInSeconds(),
                        'mail' => $mail,
                    ];
                });
            } catch (QueryException $e) {
                // Dua request pertama untuk email yang sama bisa berebut insert; ulangi sekali dengan lock.
                if (++$attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @return array{status: string, attempts_remaining: int|null, user: User|null}
     */
    public function verify(string $email, string $code): array
    {
        $email = self::normalizeEmail($email);

        return DB::transaction(function () use ($email, $code) {
            $user = $this->findUser($email);
            $row = EmailVerificationOtp::query()->where('email', $email)->lockForUpdate()->first();

            // Kode yang dibatalkan karena 5x salah: tetap laporkan batas percobaan.
            if ($user !== null && $row !== null && $row->consumed_at === null && $row->code_hash === null
                && $row->attempts >= $this->maxAttempts()) {
                return ['status' => self::ATTEMPTS_EXCEEDED, 'attempts_remaining' => 0, 'user' => null];
            }

            if ($user === null || $row === null || $row->code_hash === null || $row->consumed_at !== null) {
                return ['status' => self::INVALID, 'attempts_remaining' => null, 'user' => null];
            }

            if ($row->attempts >= $this->maxAttempts()) {
                return ['status' => self::ATTEMPTS_EXCEEDED, 'attempts_remaining' => 0, 'user' => null];
            }

            if ($row->expires_at === null || $row->expires_at->isPast()) {
                return ['status' => self::EXPIRED, 'attempts_remaining' => null, 'user' => null];
            }

            if (! Hash::check($code, $row->code_hash)) {
                $attempts = $row->attempts + 1;
                $row->forceFill(['attempts' => $attempts]);

                if ($attempts >= $this->maxAttempts()) {
                    // Batalkan kode: kode yang benar pun tidak berlaku lagi.
                    $row->forceFill(['code_hash' => null])->save();

                    return ['status' => self::ATTEMPTS_EXCEEDED, 'attempts_remaining' => 0, 'user' => null];
                }

                $row->save();

                return [
                    'status' => self::INVALID,
                    'attempts_remaining' => $this->maxAttempts() - $attempts,
                    'user' => null,
                ];
            }

            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $row->forceFill(['code_hash' => null, 'consumed_at' => now()])->save();

            return ['status' => self::VERIFIED, 'attempts_remaining' => null, 'user' => $user->refresh()];
        });
    }

    private function findUser(string $email): ?User
    {
        return User::query()->whereRaw('lower(email) = ?', [$email])->first();
    }

    private function lockRow(string $email, ?User $user): EmailVerificationOtp
    {
        $row = EmailVerificationOtp::query()->where('email', $email)->lockForUpdate()->first();

        if ($row !== null) {
            return $row;
        }

        // Insert di dalam savepoint; jika request lain menang, QueryException ditangkap dan diulang.
        DB::transaction(function () use ($email, $user) {
            EmailVerificationOtp::query()->create(['email' => $email, 'user_id' => $user?->id]);
        });

        return EmailVerificationOtp::query()->where('email', $email)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array{email: string, name: string, code: string}  $mail
     */
    private function deliver(array $mail): bool
    {
        $send = function () use ($mail): bool {
            try {
                Mail::to($mail['email'])->send(new EmailVerificationOtpMail(
                    $mail['name'],
                    $mail['code'],
                    (int) ceil($this->expiresInSeconds() / 60),
                ));

                return true;
            } catch (Throwable $e) {
                Log::warning('Email OTP verifikasi gagal dikirim. User dapat memakai kirim ulang.', [
                    'exception' => $e::class,
                    'message' => mb_substr($e->getMessage(), 0, 200),
                ]);

                return false;
            }
        };

        // issue() sudah commit transaksinya sendiri sebelum deliver() dipanggil, jadi email
        // tidak pernah terkirim untuk kode yang di-rollback. Tidak memakai DB::afterCommit karena
        // hasil kirim (otp_sent) harus diketahui sebelum respons dibuat. Pemanggil tidak boleh
        // membungkus penerbitan OTP dalam transaksi lain.
        return $send();
    }
}
