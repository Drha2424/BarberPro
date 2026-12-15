<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\EmailOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(private readonly EmailOtpService $otp) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();

        // Pesan sengaja sama untuk email salah dan password salah
        if (!$user || !Hash::check($data['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Email atau password salah.',
            ], 401);
        }

        // Password benar. Akun yang belum verifikasi (termasuk akun lama dan admin)
        // tidak diberi token; kirim OTP baru dengan menghormati cooldown.
        if ($user->email_verified_at === null) {
            $otp = $this->otp->issueForUser($user, true);
            $cooldown = $otp['status'] === EmailOtpService::COOLDOWN;

            return response()->json([
                'success' => false,
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => $cooldown
                    ? 'Email belum diverifikasi. Kode OTP sudah dikirim sebelumnya, silakan cek email Anda.'
                    : ($otp['otp_sent']
                        ? 'Email belum diverifikasi. Kode OTP telah dikirim ke email Anda.'
                        : 'Email belum diverifikasi, tetapi kode OTP gagal dikirim. Silakan gunakan kirim ulang OTP.'),
                'email' => $user->email,
                'otp_sent' => $cooldown ? false : (bool) $otp['otp_sent'],
                'otp_cooldown' => $cooldown,
                'retry_after' => $otp['retry_after'],
                'otp_expires_in' => $otp['expires_in'],
            ], 403);
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil.',
            'data' => [
                'token' => $token,
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role],
            ],
        ], 200);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role],
        ], 200);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['success' => true, 'message' => 'Logout berhasil.'], 200);
    }

    /**
     * Registrasi pelanggan. Tidak menerbitkan token: akun harus verifikasi OTP dulu,
     * token diberikan setelah OTP benar di /api/email/verify-otp.
     */
    public function register(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9]{8,15}$/'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $user = new User($data);
        $user->role = 'customer'; // ditetapkan backend, tidak bisa dari request
        $user->save();

        $otp = $this->otp->issueForUser($user, false);
        $sent = (bool) $otp['otp_sent'];

        return response()->json([
            'success' => true,
            'message' => $sent
                ? 'Registrasi berhasil. Kode OTP telah dikirim ke email Anda.'
                : 'Registrasi berhasil, tetapi kode OTP gagal dikirim. Silakan gunakan kirim ulang OTP.',
            'data' => [
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role],
                'email_verified' => false,
                'verification_required' => true,
                'otp_sent' => $sent,
                'otp_expires_in' => $otp['expires_in'],
                'resend_available_in' => $otp['retry_after'],
            ],
        ], 201);
    }
}
