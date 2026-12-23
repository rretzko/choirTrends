<?php

declare(strict_types=1);

namespace App\Enums;

enum BiographyVisibility: string
{
    case Private = 'private';
    case Members = 'members';

    public function label(): string
    {
        return match ($this) {
            self::Private => 'Only me',
            self::Members => 'ChoirTrends members',
        };
    }
}
