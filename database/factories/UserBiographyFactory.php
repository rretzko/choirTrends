<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AuthorshipType;
use App\Enums\BiographyVisibility;
use App\Models\User;
use App\Models\UserBiography;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserBiography>
 */
class UserBiographyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'content' => '<p>'.fake()->paragraph().'</p>',
            'authorship_type' => AuthorshipType::Ai,
            'visibility' => BiographyVisibility::Private,
            'ai_model' => 'claude-sonnet-5-5',
            'ai_generated_at' => now(),
            'edited_at' => null,
        ];
    }

    public function userEdited(): static
    {
        return $this->state(fn (): array => [
            'authorship_type' => AuthorshipType::User,
            'edited_at' => now(),
        ]);
    }

    public function visibleToMembers(): static
    {
        return $this->state(fn (): array => [
            'visibility' => BiographyVisibility::Members,
        ]);
    }
}
