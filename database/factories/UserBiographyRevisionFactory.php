<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AuthorshipType;
use App\Models\UserBiography;
use App\Models\UserBiographyRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserBiographyRevision>
 */
class UserBiographyRevisionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_biography_id' => UserBiography::factory(),
            'content' => '<p>'.fake()->paragraph().'</p>',
            'authorship_type' => AuthorshipType::User,
            'ai_model' => null,
            'ai_generated_at' => null,
            'edited_at' => now(),
        ];
    }
}
