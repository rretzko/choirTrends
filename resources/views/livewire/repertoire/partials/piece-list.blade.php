<ul class="divide-y divide-neutral-200 dark:divide-neutral-600">
    @foreach ($pieces as $piece)
        <li wire:key="{{ $keyPrefix }}-{{ $loop->index }}" class="flex items-start justify-between gap-4 py-2">
            <div class="min-w-0">
                <flux:heading>{{ $piece->title }}</flux:heading>
                @if ($piece->composer || $piece->arranger)
                    <flux:text size="sm">{{ collect([$piece->composer, $piece->arranger ? __('arr. :name', ['name' => $piece->arranger]) : null])->filter()->implode(', ') }}</flux:text>
                @endif
            </div>
            <div class="shrink-0 text-end">
                <flux:badge size="sm" color="sky">{{ trans_choice(':count time|:count times', $piece->timesProgrammed) }}</flux:badge>
                <flux:text size="sm" class="mt-1">{{ __('Last: :date', ['date' => $piece->lastProgrammed->format('M Y')]) }}</flux:text>
            </div>
        </li>
    @endforeach
</ul>
