<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TurnstileVerificationService
{
    public function verify(?string $token, ?string $ipAddress): bool
    {
        if (empty($token)) {
            return false;
        }

        $secretKey = (string) config('services.turnstile.secret_key');

        if (! $this->hasUsableSecret($secretKey)) {
            Log::error('Turnstile is not configured: set TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY to real keys.');

            return false;
        }

        try {
            $response = Http::asForm()->timeout(10)->post(
                'https://challenges.cloudflare.com/turnstile/v0/siteverify',
                array_filter([
                    'secret' => $secretKey,
                    'response' => $token,
                    'remoteip' => $ipAddress,
                ])
            );

            return (bool) ($response->json('success') ?? false);
        } catch (\Exception $e) {
            Log::error('Turnstile verification request failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * A real secret is required in production; Cloudflare's test secrets (1x…, 2x…, 3x…AA) would let every check pass or fail.
     */
    private function hasUsableSecret(string $secretKey): bool
    {
        if ($secretKey === '') {
            return false;
        }

        return ! (app()->isProduction() && preg_match('/^[123]x0{31}AA$/', $secretKey) === 1);
    }
}
