<div class="space-y-6">
    <div class="space-y-1">
        <flux:heading size="xl">{{ __('Your Repertoire') }}</flux:heading>
        <flux:text>{{ __('What you program, what you come back to, and what might be due for a return, based on the programs you have added.') }}</flux:text>
    </div>

    @if ($insights->programCount === 0)
        <div class="rounded-xl border border-neutral-200 bg-white px-6 py-12 text-center dark:border-neutral-700 dark:bg-neutral-900">
            <flux:icon name="chart-bar" class="mx-auto mb-3 size-10 text-neutral-300 dark:text-neutral-600" />
            <flux:heading>{{ __('No repertoire yet') }}</flux:heading>
            <flux:text class="mt-1 mb-4">{{ __('Add a concert program to start building your repertoire history.') }}</flux:text>
            <flux:button :href="route('addProgram')" variant="primary" size="sm" icon="plus">{{ __('Add Program') }}</flux:button>
        </div>
    @else
        <div class="grid gap-4 sm:grid-cols-3">
            <flux:card size="sm">
                <flux:text>{{ __('Programs') }}</flux:text>
                <flux:heading size="xl">{{ number_format($insights->programCount) }}</flux:heading>
            </flux:card>
            <flux:card size="sm">
                <flux:text>{{ __('Different pieces') }}</flux:text>
                <flux:heading size="xl">{{ number_format($insights->pieceCount) }}</flux:heading>
            </flux:card>
            <flux:card size="sm">
                <flux:text>{{ __('Programmed more than once') }}</flux:text>
                <flux:heading size="xl">{{ number_format($insights->repeatedPieceCount) }} ({{ $insights->repeatedPercent() }}%)</flux:heading>
            </flux:card>
        </div>

        <div class="grid items-start gap-6 xl:grid-cols-2">
            <flux:card class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Signature pieces') }}</flux:heading>
                    <flux:text>{{ __('The pieces you return to most.') }}</flux:text>
                </div>

                @if ($insights->signaturePieces->isEmpty())
                    <flux:text>{{ __('No piece has appeared on more than one of your programs yet.') }} <flux:link :href="route('addProgram')">{{ __('Add a past concert') }}</flux:link></flux:text>
                @else
                    @include('livewire.repertoire.partials.piece-list', ['pieces' => $insights->signaturePieces, 'keyPrefix' => 'signature'])
                @endif
            </flux:card>

            <flux:card class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Time to bring it back?') }}</flux:heading>
                    <flux:text>{{ __('Pieces that have not been on any of your programs here for at least :years years, so they may be new to your current singers.', ['years' => $bringBackYears]) }}</flux:text>
                </div>

                @if ($insights->bringBackPieces->isNotEmpty())
                    @include('livewire.repertoire.partials.piece-list', ['pieces' => $insights->bringBackPieces, 'keyPrefix' => 'bring-back'])
                @elseif ($insights->hasBringBackHistory)
                    <flux:text>{{ __('You have programmed all of your older pieces again recently.') }}</flux:text>
                @else
                    <flux:text>{{ __('This list starts once your programs go back :years years.', ['years' => $bringBackYears]) }} <flux:link :href="route('addProgram')">{{ __('Add a past concert') }}</flux:link></flux:text>
                @endif
            </flux:card>
        </div>

        <flux:card class="space-y-4">
            <div>
                <flux:heading size="lg">{{ __('New and returning') }}</flux:heading>
                <flux:text>{{ __('For each school year, how many pieces were new to your programs and how many you had programmed in an earlier year.') }}</flux:text>
            </div>

            @if ($insights->seasons->isEmpty())
                <flux:text>{{ __('This appears once you have programs from two school years.') }} <flux:link :href="route('addProgram')">{{ __('Add a past concert') }}</flux:link></flux:text>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('School year') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('New') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Returning') }}</flux:table.column>
                        <flux:table.column class="w-1/2">{{ __('Share returning') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($insights->seasons as $season)
                            <flux:table.row :key="'season-'.$season->label">
                                <flux:table.cell variant="strong" class="whitespace-nowrap">{{ $season->label }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums">{{ $season->newCount }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums">{{ $season->returningCount }}</flux:table.cell>
                                <flux:table.cell>
                                    <div class="flex items-center gap-3">
                                        <div class="h-2 flex-1 overflow-hidden rounded-full bg-neutral-200 dark:bg-neutral-600" aria-hidden="true">
                                            <div class="h-full rounded-full bg-sky-600 dark:bg-sky-400" style="width: {{ $season->returningPercent() }}%"></div>
                                        </div>
                                        <span class="w-10 text-end tabular-nums">{{ $season->returningPercent() }}%</span>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </flux:card>
    @endif
</div>
