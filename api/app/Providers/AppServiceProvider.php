<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Support\CurrentConference::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Support\IdleTokens::register();
    }
}
