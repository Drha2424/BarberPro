<?php

namespace App\Providers;

use App\Mail\Transport\BrevoApiTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Illuminate\Auth\Notifications\ResetPassword;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
{
    // Transport email Brevo lewat HTTPS API (port 443), untuk Railway yang memblokir SMTP.
    Mail::extend('brevo', function () {
        return new BrevoApiTransport(
            config('services.brevo.api_key'),
            (int) config('services.brevo.timeout', 10),
        );
    });

    ResetPassword::createUrlUsing(function ($user, string $token) {
        $frontend = rtrim(config('app.frontend_url'), '/');

        return $frontend . '/reset-password?token=' . $token
            . '&email=' . urlencode($user->getEmailForPasswordReset());
    });
}
}
