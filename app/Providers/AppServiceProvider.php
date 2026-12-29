<?php

namespace App\Providers;

use App\Http\Middleware\EnsureUserIsFounder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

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
        // Livewire re-runs these route middleware on every update request, not only on the first page load
        Livewire::addPersistentMiddleware([
            EnsureUserIsFounder::class,
        ]);

        // Configure queue rate limiter for program processing
        // Limit to 2 jobs per minute to stay under Claude API's 30K tokens/minute limit
        RateLimiter::for('program-processing', function (object $job) {
            return Limit::perMinute(2);
        });

        // Each program upload runs the AI: limit how many one director can send in an hour
        RateLimiter::for('program-uploads', function (Request $request) {
            return Limit::perHour((int) config('services.ai_limits.program_uploads_per_hour'))
                ->by('program-uploads|'.$request->user()?->id)
                ->response(fn () => redirect()->route('addProgram')->withErrors([
                    'error' => __('You have uploaded several programs in the last hour. Please wait a little while and try again.'),
                ]));
        });

        // Allow authenticated users to upload files via Vapor's signed S3 URLs
        Gate::define('uploadFiles', function ($user, $bucket) {
            return true;
        });
    }
}
