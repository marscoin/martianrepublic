<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/wallet/dashboard';

    public const CHECK = '/check';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });

        // Civic identity moves: each request mails the account, so few per hour.
        RateLimiter::for('civic-move', function (Request $request) {
            return Limit::perHour(5)->by('user:'.(optional($request->user())->id ?: $request->ip()))
                ->response(fn (Request $request, array $headers) => response()->json(
                    ['error' => 'Too many move requests. Please wait an hour and try again.'], 429, $headers
                ));
        });
        RateLimiter::for('civic-move-status', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('civic-identity', fn (Request $request) => Limit::perMinute(30)->by('user:'.(optional($request->user())->id ?: $request->ip())));
        RateLimiter::for('civic-move-web', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        RateLimiter::for('claims-notice', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('civic-move-requests', fn (Request $request) => Limit::perMinute(30)->by('user:'.(optional($request->user())->id ?: $request->ip())));
        RateLimiter::for('civic-move-request', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('civic-move-pin', fn (Request $request) => Limit::perHour(20)->by($request->ip()));
        RateLimiter::for('civic-todo', fn (Request $request) => Limit::perMinute(30)->by('user:'.(optional($request->user())->id ?: $request->ip())));
        // A citizen clearing an applicant's picture or video, on the website
        // or in the app: rare, and each one posts in the forum.
        RateLimiter::for('application-rejections', fn (Request $request) => [
            Limit::perMinute(3)->by('minute:'.(optional($request->user())->id ?: $request->ip())),
            Limit::perDay(20)->by('day:'.(optional($request->user())->id ?: $request->ip())),
        ]);
        RateLimiter::for('application-status', fn (Request $request) => Limit::perMinute(30)->by('user:'.(optional($request->user())->id ?: $request->ip())));
        // Wallet calls that make the node scan its UTXO set or relay a
        // transaction. The wallet page asks for each discovered address's
        // history at once, hence the higher history limit.
        $byUser = fn (Request $request) => 'user:'.(optional($request->user())->id ?: $request->ip());
        RateLimiter::for('wallet-history', fn (Request $request) => Limit::perMinute(120)->by($byUser($request)));
        RateLimiter::for('wallet-utxos', fn (Request $request) => Limit::perMinute(20)->by($byUser($request)));
        RateLimiter::for('wallet-broadcast', fn (Request $request) => Limit::perMinute(10)->by($byUser($request)));
        // Website uploads (pictures, videos, logbook entries, JSON records):
        // each one writes a file and pins it to IPFS.
        RateLimiter::for('web-uploads', fn (Request $request) => [
            Limit::perMinute(10)->by('minute:'.(optional($request->user())->id ?: $request->ip())),
            Limit::perHour(60)->by('hour:'.(optional($request->user())->id ?: $request->ip())),
        ]);
    }
}
