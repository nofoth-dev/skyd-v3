<?php

namespace App\Providers;

use App\Services\FactorRegistry;
use Illuminate\Support\ServiceProvider;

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
        // Overlay the admin-edited factor table (FactorSetting) on top of the
        // config/factors.php defaults so FactorCalculator and the Blade views
        // read the effective values through plain `config('factors...')` with no
        // changes on their side. Cache-backed and table-guarded — a no-op before
        // the table exists (fresh install / migrate:fresh / CI).
        config(['factors' => FactorRegistry::resolved()]);
    }
}
