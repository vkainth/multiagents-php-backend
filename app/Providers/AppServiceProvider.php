<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
// use App\Models\Auth\FirebaseUser;
use Laravel\Cashier\Cashier;
use Stripe\Stripe;
use App\Models\Places;
use App\Observers\PlacesObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // --------- as BCCHv1 [BEGINS] ------------
        // if($this->app->environment() == 'local') {
        //     $this->app->register('\Laracademy\Generators\GeneratorsServiceProvider');
        // }
        // --------- as BCCHv1 [ENDS] ------------
        
        // $this->app->usePublicPath(base_path().'/../public_html/public'); // lv-11+ > point to non-default public folder
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Places::observe(PlacesObserver::class);

        config(['debugbar.enabled' => ('12376' == request()->cookie('user_id'))]);
        // --------- as BCCHv1 [BEGINS] ------------
        
        // \URL::forceScheme('https'); 

        // // Cashier::useCustomerModel(FirebaseUser::class);
        // Cashier::useCurrency('cad', '$');

        Validator::extend('phone', function($attribute, $value, $parameters, $validator) {
            return preg_match('%^(?:(?:\(?(?:00|\+)([1-4]\d\d|[1-9]\d?)\)?)?[\-\.\ \\\/]?)?((?:\(?\d{1,}\)?[\-\.\ \\\/]?){0,})(?:[\-\.\ \\\/]?(?:#|ext\.?|extension|x)[\-\.\ \\\/]?(\d+))?$%i', $value) && strlen($value) >= 10;
        });

        Validator::replacer('phone', function($message, $attribute, $rule, $parameters) {
            return str_replace(':attribute',$attribute, ':attribute is invalid phone number');
        });

        Validator::extend('phone1', function($attribute, $value, $parameters, $validator) {
            return preg_match('%^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\s\./0-9]*$%i', $value) && strlen($value) >= 10;
        });

        Validator::replacer('phone1', function($message, $attribute, $rule, $parameters) {
            return str_replace(':attribute',$attribute, ':attribute is invalid phone number');
        });

        Validator::extend('url1', function($attribute, $value, $parameters, $validator) {
            return preg_match('/^(http:\/\/www\.|https:\/\/www\.|http:\/\/|https:\/\/)?[a-z0-9]+([\-\.]{1}[a-z0-9]+)*\.[a-z]{2,5}(:[0-9]{1,5})?(\/.*)?$/', $value);
        });

        Validator::replacer('url1', function($message, $attribute, $rule, $parameters) {
            return str_replace(':attribute',$attribute, ':attribute is invalid url');
        });

        // setlocale(LC_MONETARY, 'en_US.UTF-8');
        // --------- as BCCHv1 [ENDS] ------------
        
        /**
         * Named limiter for the agent-portal API.
         *
         * It previously used the inline form, 'throttle:120,1'. An unnamed
         * throttle keys on $prefix . sha1(domain|ip) with $prefix empty, which
         * is the SAME key the api middleware group's own throttle increments on
         * every api-internal request. The portal was therefore checking a
         * counter driven by all site traffic against its own limit of 120, so
         * once total API traffic passed 120/min every agent-portal request
         * started returning 429 regardless of portal activity.
         *
         * A named limiter is keyed md5($limiterName . $limit->key)
         * (ThrottleRequests, line 131), giving this surface a bucket of its own.
         * The key mirrors the original signature so the semantics are otherwise
         * unchanged: 120 requests per minute per domain+IP.
         */
        RateLimiter::for('agent-portal', function ($request) {
            return Limit::perMinute(120)->by(
                ($request->route()?->getDomain() ?? '') . '|' . $request->ip()
            );
        });

        /**
         * Invite redemption and password reset.
         *
         * Keyed on the TOKEN or the email address, not the IP: every one of these
         * requests reaches Laravel from the Next.js container, so an IP-keyed limit is a
         * single bucket shared by every visitor on the platform. It cannot slow an
         * attacker down and it will happily lock out the one person trying to accept an
         * invite - which it did twice during testing.
         *
         * The real protections are elsewhere and are tested: the token is 48 random
         * characters, and PortalPasswordReset caps requests per address at three per
         * quarter hour so nobody can be mail-bombed.
         */
        /**
         * Visitor sign-up and sign-in.
         *
         * Keyed on the identity being used, NOT the IP. Every one of these requests
         * reaches Laravel from the Next.js container, so an IP-keyed limit is one bucket
         * shared by every visitor on every site: with 'throttle:20,1' the whole platform
         * got twenty sign-ups a minute between them, and once ordinary traffic exceeded
         * that the endpoint returned 429 to everybody, permanently. It did - every
         * registration request on findfraservalleyhomes and suburbia was being rejected.
         *
         * Per-identity is also the limit that actually means something: it stops one
         * address being hammered, which is what brute-force protection is for.
         */
        /**
         * Backstop for the whole internal API.
         *
         * Every request here comes from the Next.js container, so this is one shared
         * bucket by construction. It exists to stop a runaway loop, not to police
         * visitors - per-visitor limits live on the individual routes that need them.
         */
        RateLimiter::for('api-internal', function ($request) {
            return Limit::perMinute(5000)->by('api-internal|' . $request->ip());
        });

        RateLimiter::for('visitor-auth', function ($request) {
            $identity = strtolower(trim(
                (string) ($request->input('email') ?: $request->input('phone') ?: '')
            ));

            // No identity to key on (OAuth redirects): fall back to IP, but generously,
            // because that IP is the whole platform.
            if ($identity === '') {
                return Limit::perMinute(300)->by('visitor-auth-ip|' . $request->ip());
            }

            return Limit::perMinute(10)->by('visitor-auth|' . sha1($identity));
        });

        RateLimiter::for('portal-token', function ($request) {
            $key = $request->input('token')
                ?? $request->query('token')
                ?? strtolower((string) $request->input('email'))
                ?: $request->ip();

            return Limit::perMinute(30)->by('portal-token|' . sha1((string) $key));
        });

        Gate::define('dev-dj', function ($user=null) {
            return in_array($user->email??auth()->user()?->email??'-', ['diljeet@pixilink.com']);
        });
        Gate::define('dev-dj-approve', function ($user=null) {
            return in_array($user->email??auth()->user()?->email??'-', ['diljeet@pixilink.com','varinder@pixilink.com']);
        });
        Gate::define('pixi-dev', function ($user=null) {
            return in_array($user->email??auth()->user()?->email??'-', ['diljeet@pixilink.com']);
        });
        Gate::define('pixi-devs', function ($user=null) {
            return in_array($user->email??auth()->user()?->email??'-', ['diljeet@pixilink.com','varinder@pixilink.com','parvinder@pixilink.com']);
        });
        Gate::define('pixi-member', function ($user=null) {
            return in_array(substr(strstr($user->email??auth()->user()?->email??'-','@'),1), ['pixilink.com','bccondosandhomes.com','bccondos.net','6717000.com']);
        });

        Stripe::setApiKey(config('services.stripe.secret'));
    }
}
