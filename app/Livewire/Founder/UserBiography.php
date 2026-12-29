<?php

declare(strict_types=1);

namespace App\Livewire\Founder;

use App\Enums\UserRole;
use App\Jobs\GenerateUserBiography;
use App\Livewire\Concerns\EnsuresFounder;
use App\Models\User;
use App\Models\UserBiography as UserBiographyModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the Founder read any director's biography. When there is none, an AI preview is written and
 * shown but never saved; the Founder cannot add, edit or save a biography here.
 */
class UserBiography extends Component
{
    use EnsuresFounder;

    private const SEARCH_RESULT_LIMIT = 10;

    public string $search = '';

    public ?int $selectedUserId = null;

    public bool $generating = false;

    public function mount(): void
    {
        $this->authorizeFounder();
    }

    public function selectUser(int $userId): void
    {
        $this->authorizeFounder();

        $user = User::query()->whereKey($userId)->first();

        if ($user === null || $user->isAssistant()) {
            return;
        }

        $this->selectedUserId = $user->id;
        $this->search = '';
        $this->generating = false;

        if (! UserBiographyModel::query()->where('user_id', $user->id)->exists()) {
            GenerateUserBiography::request($user->id, GenerateUserBiography::previewCacheKey($user->id));
            $this->checkPreviewStatus();
        }
    }

    public function clearSelection(): void
    {
        $this->selectedUserId = null;
        $this->generating = false;
    }

    public function checkPreviewStatus(): void
    {
        $this->authorizeFounder();

        $result = $this->selectedUserId !== null ? $this->previewResult($this->selectedUserId) : null;

        $this->generating = ($result['status'] ?? null) === 'pending';
    }

    /**
     * Throw away a failed preview and ask again.
     */
    public function retryPreview(): void
    {
        $this->authorizeFounder();

        if ($this->selectedUserId === null) {
            return;
        }

        Cache::forget(GenerateUserBiography::previewCacheKey($this->selectedUserId));

        $this->selectUser($this->selectedUserId);
    }

    public function render(): View
    {
        $selectedUser = $this->selectedUserId !== null ? User::query()->find($this->selectedUserId) : null;
        $biography = $selectedUser !== null
            ? UserBiographyModel::query()->where('user_id', $selectedUser->id)->first()
            : null;

        return view('livewire.founder.user-biography', [
            'matches' => $this->matches(),
            'selectedUser' => $selectedUser,
            'biography' => $biography,
            'preview' => $selectedUser !== null && $biography === null ? $this->previewResult($selectedUser->id) : null,
        ])->layout('components.layouts.app', ['title' => __('User Biography')]);
    }

    /**
     * @return Collection<int, User>
     */
    private function matches(): Collection
    {
        $term = trim($this->search);

        if (mb_strlen($term) < 2) {
            return new Collection;
        }

        return User::query()
            ->where('role', '!=', UserRole::Assistant->value)
            ->where(fn ($query) => $query
                ->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%"))
            ->orderBy('alpha_name')
            ->limit(self::SEARCH_RESULT_LIMIT)
            ->get();
    }

    /**
     * @return array{status: string, content?: string, model?: string, error?: string}|null
     */
    private function previewResult(int $userId): ?array
    {
        return Cache::get(GenerateUserBiography::previewCacheKey($userId));
    }

    private function authorizeFounder(): void
    {
        abort_unless(auth()->user()?->isFounder(), Response::HTTP_FORBIDDEN);
    }
}
