<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Auth\EmailOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    public function __construct(private readonly EmailOtpService $otp) {}

    /**
     * Verifikasi kode OTP. Berhasil: email_verified_at diisi dan token Sanctum diberikan.
     */
    public function verify(Request $request): JsonResponse
    {
        $request->merge([
            'email' => EmailOtpService::normalizeEmail((string) $request->input('email')),
            'otp' => is_string($request->input('otp')) ? trim($request->input('otp')) : $request->input('otp'),
        ]);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
        ]);

        $result = $this->otp->verify($data['email'], $data['otp']);

        switch ($result['status']) {
            case EmailOtpService::VERIFIED:
                $user = $result['user'];

                return response()->json([
                    'success' => true,
                    'message' => 'Email berhasil diverifikasi.',
                    'data' => [
                        'token' => $user->createToken('auth-token')->plainTextToken,
                        'user' => [
                            'id' => $user->id,
                            'name' => $user->name,
                            'email' => $user->email,
                            'role' => $user->role,
                            'email_verified' => true,
                        ],
                    ],
                ], 200);

            case EmailOtpService::EXPIRED:
                return response()->json([
                    'success' => false,
                    'code' => 'OTP_EXPIRED',
                    'message' => 'Kode OTP sudah kedaluwarsa. Silakan minta kode baru.',
                ], 422);

            case EmailOtpService::ATTEMPTS_EXCEEDED:
                return response()->json([
                    'success' => false,
                    'code' => 'OTP_ATTEMPTS_EXCEEDED',
                    'message' => 'Terlalu banyak kode salah. Silakan minta kode baru.',
                    'attempts_remaining' => 0,
                ], 422);

            default:
                $body = [
                    'success' => false,
                    'code' => 'OTP_INVALID',
                    'message' => 'Kode OTP salah atau tidak berlaku. Periksa kode atau minta kode baru.',
                ];

                if ($result['attempts_remaining'] !== null) {
                    $body['attempts_remaining'] = $result['attempts_remaining'];
                }

                return response()->json($body, 422);
        }
    }

    /**
     * Kirim ulang OTP. Respons selalu sama untuk email terdaftar, tidak terdaftar,
     * maupun sudah terverifikasi.
     */
    public function resend(Request $request): JsonResponse
    {
        $request->merge(['email' => EmailOtpService::normalizeEmail((string) $request->input('email'))]);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $result = $this->otp->resendByEmail($data['email']);

        // Cooldown berlaku sama untuk email terdaftar maupun tidak, jadi 429 tidak membocorkan email.
        if ($result['status'] === EmailOtpService::COOLDOWN) {
            return response()->json([
                'success' => false,
                'code' => 'OTP_RESEND_COOLDOWN',
                'message' => 'Tunggu sebentar sebelum meminta kode OTP baru.',
                'retry_after' => $result['retry_after'],
            ], 429)->header('Retry-After', (string) $result['retry_after']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Jika email terdaftar dan belum diverifikasi, kode OTP baru telah dikirim.',
            'data' => [
                'email' => $data['email'],
                'otp_expires_in' => $this->otp->expiresInSeconds(),
                'resend_available_in' => $this->otp->cooldownSeconds(),
            ],
        ], 200);
    }
}
