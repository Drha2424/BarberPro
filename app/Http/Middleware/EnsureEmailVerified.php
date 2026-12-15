<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tolak akun yang belum memverifikasi email, termasuk token lama milik akun lama
 * yang email_verified_at-nya masih null. Berlaku juga untuk admin.
 */
class EnsureEmailVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->email_verified_at === null) {
            return response()->json([
                'success' => false,
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Email belum diverifikasi. Silakan verifikasi dengan kode OTP.',
                'email' => $user->email,
            ], 403);
        }

        return $next($request);
    }
}
