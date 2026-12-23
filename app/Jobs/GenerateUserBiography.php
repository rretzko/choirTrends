<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Services\UserBiographyService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Writes a biography and leaves it in the cache under $cacheKey. It never saves one: the page that
 * asked for it decides, so a Founder preview stays unsaved.
 */
class GenerateUserBiography implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(
        public int $userId,
        public string $cacheKey,
    ) {}

    /** Where a biography the director asked for waits until their page saves it. */
    public static function ownerCacheKey(int $userId): string
    {
        return "user_biography_owner_{$userId}";
    }

    /** Where a Founder's unsaved preview of a director's biography is kept. */
    public static function previewCacheKey(int $userId): string
    {
        return "user_biography_preview_{$userId}";
    }

    /**
     * Mark the request as pending and queue it, unless one is already waiting or finished under this key.
     */
    public static function request(int $userId, string $cacheKey): void
    {
        if (Cache::has($cacheKey)) {
            return;
        }

        Cache::put($cacheKey, ['status' => 'pending'], now()->addMinutes(15));

        self::dispatch($userId, $cacheKey);
    }

    public function handle(UserBiographyService $service): void
    {
        $user = User::findOrFail($this->userId);

        Cache::put($this->cacheKey, [
            'status' => 'completed',
            'content' => $service->generate($user),
            'model' => $service->model(),
        ], now()->addHour());
    }

    public function failed(?\Throwable $exception): void
    {
        Log::error('GenerateUserBiography failed', [
            'user_id' => $this->userId,
            'error' => $exception?->getMessage(),
        ]);

        Cache::put($this->cacheKey, [
            'status' => 'failed',
            'error' => $exception?->getMessage() ?? 'The biography could not be written.',
        ], now()->addMinutes(15));
    }
}
