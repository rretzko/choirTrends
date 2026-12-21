<?php

declare(strict_types=1);

namespace App\Livewire\Programs;

use App\Services\BinderPage;
use App\Services\BinderService;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Component;

class Binder extends Component
{
    public function render(BinderService $binder): View
    {
        $pages = $binder->pagesFor((int) Auth::id());

        return view('livewire.programs.binder', [
            'pages' => $pages,
            'tabs' => $pages->map(fn (BinderPage $page): string => $page->schoolYear)->unique(),
            'schoolNames' => $pages->map(fn (BinderPage $page): ?string => $page->program->school?->school_name)->filter()->unique()->values(),
            'programCount' => $pages->unique(fn (BinderPage $page): int => $page->program->id)->count(),
        ])->layout('components.layouts.app', ['title' => __('Your Binder')]);
    }
}
