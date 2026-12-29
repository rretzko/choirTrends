<?php

declare(strict_types=1);

namespace App\Livewire\Settings;

use App\Enums\AuthorshipType;
use App\Enums\BiographyVisibility;
use App\Jobs\GenerateUserBiography;
use App\Models\User;
use App\Models\UserBiography;
use App\Models\UserPrivacy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;
use Mews\Purifier\Facades\Purifier;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in director's own biography. The first visit asks the AI to write it; while a Founder is
 * impersonating, the page is read-only and never writes one.
 */
class Biography extends Component
{
    public bool $generating = false;

    public bool $editing = false;

    public string $content = '';

    public string $visibility = 'private';

    public ?string $generationError = null;

    public function mount(): void
    {
        abort_if($this->user()->isAssistant(), Response::HTTP_FORBIDDEN);

        $biography = $this->biography();

        if ($biography !== null) {
            $this->visibility = $biography->visibility->value;
        }

        $this->generating = ! $this->isImpersonating() && Cache::has($this->cacheKey());
    }

    /**
     * Runs once the page has loaded: the first visit asks for a biography, and a finished one waiting from an earlier visit is saved.
     */
    public function startInitialGeneration(): void
    {
        if ($this->isImpersonating()) {
            return;
        }

        if ($this->biography() === null) {
            GenerateUserBiography::request($this->user()->id, $this->cacheKey());
            $this->generating = true;
        }

        $this->checkGenerationStatus();
    }

    public function regenerate(): void
    {
        $this->ensureNotImpersonating();

        $this->generationError = null;
        $this->editing = false;

        $throttleKey = 'biography-regenerate|'.$this->user()->id;

        if (RateLimiter::tooManyAttempts($throttleKey, (int) config('services.ai_limits.biography_regenerations_per_day'))) {
            $this->generationError = __('You have updated your biography with AI several times today. Please try again tomorrow, or edit it yourself.');
            $this->modal('confirm-regenerate')->close();

            return;
        }

        RateLimiter::hit($throttleKey, 86400);

        GenerateUserBiography::request($this->user()->id, $this->cacheKey());
        $this->generating = true;

        $this->modal('confirm-regenerate')->close();
    }

    public function checkGenerationStatus(): void
    {
        if ($this->isImpersonating()) {
            $this->generating = false;

            return;
        }

        /** @var array{status: string, content?: string, model?: string, error?: string}|null $result */
        $result = Cache::get($this->cacheKey());

        if ($result === null) {
            if ($this->generating) {
                $this->generationError = __('Writing the biography took too long. Please try again.');
            }

            $this->generating = false;

            return;
        }

        if ($result['status'] === 'pending') {
            $this->generating = true;

            return;
        }

        Cache::forget($this->cacheKey());
        $this->generating = false;

        if ($result['status'] === 'failed') {
            $this->generationError = __('The biography could not be written right now. Please try again in a few minutes.');

            return;
        }

        $biography = $this->biography();
        $content = (string) ($result['content'] ?? '');
        $model = $result['model'] ?? null;

        if ($biography === null) {
            UserBiography::create([
                'user_id' => $this->user()->id,
                'content' => $content,
                'authorship_type' => AuthorshipType::Ai,
                'visibility' => BiographyVisibility::Private,
                'ai_model' => $model,
                'ai_generated_at' => now(),
            ]);
        } else {
            $biography->replaceWithAiVersion($content, $model);
        }
    }

    public function edit(): void
    {
        $this->ensureNotImpersonating();

        $biography = $this->biography();

        if ($biography === null) {
            return;
        }

        $this->content = $biography->content;
        $this->editing = true;
    }

    public function cancelEdit(): void
    {
        $this->editing = false;
        $this->content = '';
        $this->resetValidation();
    }

    public function save(): void
    {
        $this->ensureNotImpersonating();

        $biography = $this->biography();

        if ($biography === null) {
            return;
        }

        $this->validate([
            'content' => ['required', 'string', 'max:20000'],
        ], [
            'content.required' => __('Your biography cannot be empty.'),
            'content.max' => __('Your biography is too long.'),
        ]);

        $clean = trim((string) Purifier::clean($this->content, 'program_notes'));

        if (trim(strip_tags($clean)) === '') {
            $this->addError('content', __('Your biography cannot be empty.'));

            return;
        }

        $biography->update([
            'content' => $clean,
            'authorship_type' => AuthorshipType::User,
            'edited_at' => now(),
        ]);

        $this->cancelEdit();
    }

    public function updatedVisibility(): void
    {
        $this->ensureNotImpersonating();

        $this->validate([
            'visibility' => ['required', Rule::enum(BiographyVisibility::class)],
        ]);

        $this->biography()?->update(['visibility' => $this->visibility]);
    }

    public function restorePrevious(): void
    {
        $this->ensureNotImpersonating();

        $this->biography()?->restoreLatestRevision();
        $this->editing = false;

        $this->modal('confirm-restore')->close();
    }

    public function render(): View
    {
        $biography = $this->biography();

        return view('livewire.settings.biography', [
            'biography' => $biography,
            'hasRevision' => $biography?->revisions()->exists() ?? false,
            'isImpersonating' => $this->isImpersonating(),
            'visibilityOptions' => BiographyVisibility::cases(),
            'hidesNameOrSchool' => UserPrivacy::query()->where('user_id', $this->user()->id)
                ->where(fn ($query) => $query->where('name', true)->orWhere('school', true))
                ->exists(),
        ]);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    /**
     * Read fresh each time, since a cached relation would go stale between Livewire requests.
     */
    private function biography(): ?UserBiography
    {
        return UserBiography::query()->where('user_id', $this->user()->id)->first();
    }

    private function cacheKey(): string
    {
        return GenerateUserBiography::ownerCacheKey($this->user()->id);
    }

    private function isImpersonating(): bool
    {
        return session()->has('impersonating_from');
    }

    private function ensureNotImpersonating(): void
    {
        abort_if($this->isImpersonating(), Response::HTTP_FORBIDDEN);
    }
}
