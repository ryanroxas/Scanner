<?php

namespace App\Providers;

use Illuminate\Mail\Markdown;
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
        // Scan findings quote attacker-controlled text (script srcs, header values) from
        // the very pages we suspect are compromised. Blade escapes HTML, but the report
        // mail renders through CommonMark, so markdown link/image syntax would otherwise
        // reach the operator as a live link. This escapes '[' and '<' for markdown mail.
        Markdown::withSecuredEncoding();
    }
}
