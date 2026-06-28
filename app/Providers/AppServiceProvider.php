<?php

namespace App\Providers;

use App\Services\FactorRegistry;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestReceived;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope — LOCAL ONLY, never production. It's a require-dev package
        // (prod runs `composer install --no-dev`, so the class is absent there),
        // and it's also kept out of auto-discovery via composer.json
        // dont-discover. The double guard (env=local AND class_exists) means
        // this block is a hard no-op anywhere but a local dev machine.
        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(\App\Providers\TelescopeServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Apply the admin-edited factor overlay (FactorSetting) over the
        // config/factors.php defaults so every `config('factors...')` reader
        // (FactorCalculator + the two Blade views) transparently sees the
        // override. Cache-backed (Cache::rememberForever, key app:factors:resolved)
        // and table-guarded — a no-op before the table exists.
        $this->applyFactorOverlay();

        // --- Octane staleness fix --------------------------------------------
        // Under Octane the app boots ONCE per worker, so the line above runs only
        // at worker start. When an admin saves /rules, FactorSetting::saved fires
        // Cache::forget(app:factors:resolved) and RulesController re-applies the
        // overlay IN THAT WORKER ONLY. Other warm workers keep their stale
        // in-memory config('factors') until they restart -> wrong K / KPI math
        // for requests they serve.
        //
        // Fix: re-apply the overlay at the start of EVERY request when running
        // under Octane. This is cheap — resolved() returns the cached value
        // (recomputed only after a /rules save invalidates the cache). The event
        // class only exists when laravel/octane is installed, so guard on it so
        // CLI/php-fpm boots don't error.
        if (class_exists(RequestReceived::class) && $this->app->bound('events')) {
            $this->app['events']->listen(
                RequestReceived::class,
                function (): void {
                    $this->applyFactorOverlay();
                }
            );
        }
    }

    /**
     * Push the resolved (overlaid) factor table into runtime config.
     */
    private function applyFactorOverlay(): void
    {
        config(['factors' => FactorRegistry::resolved()]);
    }
}
