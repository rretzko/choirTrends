<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use Symfony\Component\HttpFoundation\Response;

/**
 * Founder-only components check access on every request, not only when the page first loads:
 * Livewire runs boot hooks before each action, so no button works for anyone but the Founder.
 */
trait EnsuresFounder
{
    public function bootEnsuresFounder(): void
    {
        abort_unless(auth()->user()?->isFounder() ?? false, Response::HTTP_FORBIDDEN);
    }
}
