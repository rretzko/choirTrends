<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AuthorshipType;
use Carbon\CarbonInterface;
use Database\Factories\UserBiographyRevisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An earlier version of a biography, kept when an AI update replaced it.
 *
 * @property int $id
 * @property int $user_biography_id
 * @property string $content
 * @property AuthorshipType $authorship_type
 * @property string|null $ai_model
 * @property CarbonInterface|null $ai_generated_at
 * @property CarbonInterface|null $edited_at
 */
class UserBiographyRevision extends Model
{
    /** @use HasFactory<UserBiographyRevisionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_biography_id',
        'content',
        'authorship_type',
        'ai_model',
        'ai_generated_at',
        'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'authorship_type' => AuthorshipType::class,
            'ai_generated_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<UserBiography, $this> */
    public function biography(): BelongsTo
    {
        return $this->belongsTo(UserBiography::class, 'user_biography_id');
    }
}
