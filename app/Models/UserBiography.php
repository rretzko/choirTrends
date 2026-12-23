<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AuthorshipType;
use App\Enums\BiographyVisibility;
use Carbon\CarbonInterface;
use Database\Factories\UserBiographyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A director's biography: written by AI from their ChoirTrends data (and public web sources), optionally edited by them.
 *
 * @property int $id
 * @property int $user_id
 * @property string $content
 * @property AuthorshipType $authorship_type
 * @property BiographyVisibility $visibility
 * @property string|null $ai_model
 * @property CarbonInterface|null $ai_generated_at
 * @property CarbonInterface|null $edited_at
 * @property-read User $user
 */
class UserBiography extends Model
{
    /** @use HasFactory<UserBiographyFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'content',
        'authorship_type',
        'visibility',
        'ai_model',
        'ai_generated_at',
        'edited_at',
    ];

    protected $attributes = [
        'authorship_type' => 'ai',
        'visibility' => 'private',
    ];

    protected function casts(): array
    {
        return [
            'authorship_type' => AuthorshipType::class,
            'visibility' => BiographyVisibility::class,
            'ai_generated_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<UserBiographyRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(UserBiographyRevision::class);
    }

    /** @return HasOne<UserBiographyRevision, $this> */
    public function latestRevision(): HasOne
    {
        return $this->hasOne(UserBiographyRevision::class)->latestOfMany();
    }

    public function isUserEdited(): bool
    {
        return $this->authorship_type === AuthorshipType::User;
    }

    /** "Last Edited" for a biography the director changed, otherwise "Last Updated" by AI. */
    public function timestampLabel(): string
    {
        return $this->isUserEdited() ? 'Last Edited' : 'Last Updated';
    }

    public function displayTimestamp(): ?CarbonInterface
    {
        return $this->isUserEdited() ? $this->edited_at : $this->ai_generated_at;
    }

    /**
     * Keep the current text so the director can go back to it, then replace it with a new AI version.
     */
    public function replaceWithAiVersion(string $content, ?string $model): void
    {
        $this->revisions()->create([
            'content' => $this->content,
            'authorship_type' => $this->authorship_type,
            'ai_model' => $this->ai_model,
            'ai_generated_at' => $this->ai_generated_at,
            'edited_at' => $this->edited_at,
        ]);

        $this->update([
            'content' => $content,
            'authorship_type' => AuthorshipType::Ai,
            'ai_model' => $model,
            'ai_generated_at' => now(),
        ]);
    }

    /**
     * Put the most recently kept version back. It leaves the list of kept versions, so pressing again goes further back.
     */
    public function restoreLatestRevision(): bool
    {
        $revision = $this->revisions()->latest('id')->first();

        if ($revision === null) {
            return false;
        }

        $this->update([
            'content' => $revision->content,
            'authorship_type' => $revision->authorship_type,
            'ai_model' => $revision->ai_model,
            'ai_generated_at' => $revision->ai_generated_at,
            'edited_at' => $revision->edited_at,
        ]);

        $revision->delete();

        return true;
    }
}
