<?php

declare(strict_types=1);

namespace App\Livewire\Repertoire;

use App\Services\RepertoireInsightsService;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Component;

class Index extends Component
{
    public function render(RepertoireInsightsService $insights): View
    {
        return view('livewire.repertoire.index', [
            'insights' => $insights->forUser((int) Auth::id()),
            'bringBackYears' => RepertoireInsightsService::BRING_BACK_YEARS,
        ])->layout('components.layouts.app', ['title' => __('Your Repertoire')]);
    }
}
