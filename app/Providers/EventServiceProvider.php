<?php

namespace App\Providers;

use App\Services\TwoFactorSession;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        // Every web sign-in (password, QR hand-off, remember-me cookie) notes
        // when it happened, for EnforceSessionEpoch, and starts without the
        // second sign-in step (TwoFactorSession) until it passes it again.
        Event::listen(Login::class, function (Login $event) {
            $guard = Auth::guard($event->guard);
            if ($guard instanceof SessionGuard) {
                $guard->getSession()->put('auth_since', now()->getTimestamp());
                $guard->getSession()->forget(TwoFactorSession::KEY);
            }
        });
    }
}
