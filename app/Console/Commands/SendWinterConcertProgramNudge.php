<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Mail\WinterConcertProgramNudge;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

class SendWinterConcertProgramNudge extends Command
{
    protected $signature = 'programs:nudge-winter
        {--preview : Send only to the founder for preview, even if the founder already has a winter program}
        {--dry-run : Show recipient count without sending}';

    protected $description = 'Email verified directors who have no winter concert program (September–January event date) for the current school year';

    public function handle(): int
    {
        $now = now();
        $schoolYearStartYear = $now->month >= 9 ? $now->year : $now->year - 1;
        $winterStart = Carbon::create($schoolYearStartYear, 9, 1)->startOfDay();
        $springStart = Carbon::create($schoolYearStartYear + 1, 2, 1)->startOfDay();

        $users = $this->option('preview')
            ? User::query()->where('email', config('app.founder'))->get()
            : User::query()
                ->whereNotNull('email_verified_at')
                ->where('role', UserRole::Director)
                ->whereDoesntHave('programs', function ($q) use ($winterStart, $springStart): void {
                    $q->where('event_date', '>=', $winterStart->toDateString())
                        ->where('event_date', '<', $springStart->toDateString());
                })
                ->get();

        if ($this->option('dry-run')) {
            $this->info("Dry run: would send to {$users->count()} director(s) with no winter program between {$winterStart->toDateString()} and {$springStart->subDay()->toDateString()}.");

            return self::SUCCESS;
        }

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($users as $user) {
            $cacheKey = "winter_concert_nudge:{$schoolYearStartYear}:{$user->id}";

            if (! $this->option('preview') && Cache::has($cacheKey)) {
                $skipped++;

                continue;
            }

            try {
                Mail::to($user)->queue(new WinterConcertProgramNudge($user));

                if (! $this->option('preview')) {
                    Cache::put($cacheKey, true, now()->addYear());
                }

                $sent++;
            } catch (\Throwable $e) {
                $this->error("Failed to queue for {$user->email}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->info("Winter concert program nudge queued: {$sent}, skipped: {$skipped}, failed: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
