<div>
    <div class="mx-auto max-w-5xl space-y-6">
        <div>
            <flux:heading size="xl">{{ __('Import Songs') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Add songs to the catalog from a CSV with the columns Title, Composer, Arranger and Voicing. Songs already in the catalog are not added again, and rows that need a closer look are skipped and listed below. New songs are marked Imported and are not linked to any director.') }}</flux:text>
        </div>

        <form wire:submit="check" class="flex flex-wrap items-end gap-3">
            <flux:field class="min-w-72 flex-1">
                <flux:label>{{ __('CSV file') }}</flux:label>
                <flux:input type="file" wire:model="csvFile" accept=".csv,text/csv" />
                <flux:error name="csvFile" />
            </flux:field>

            <flux:button type="submit" icon="magnifying-glass" wire:loading.attr="disabled" wire:target="csvFile,check">{{ __('Check file') }}</flux:button>
        </form>

        @if ($report !== [])
            @if ($imported)
                <flux:callout icon="check-circle" color="green" :heading="__(':count songs added to the catalog', ['count' => $counts['added']])">
                    <flux:callout.text>{{ __('Fix the rows under Needs review in your CSV, then check and import it again: songs already added will show as In catalog.') }}</flux:callout.text>
                </flux:callout>
            @else
                <flux:callout icon="information-circle" color="sky" :heading="__('Nothing has been saved yet')">
                    <flux:callout.text>{{ __('This is what an import would do. Rows under Needs review will be skipped.') }}</flux:callout.text>
                </flux:callout>
            @endif

            <div class="flex flex-wrap items-center gap-2">
                <flux:badge color="green">{{ $imported ? __('Added') : __('New') }}: {{ $counts['added'] }}</flux:badge>
                <flux:badge color="zinc">{{ __('In catalog') }}: {{ $counts['in_catalog'] }}</flux:badge>
                <flux:badge color="zinc">{{ __('Repeated in file') }}: {{ $counts['repeated'] }}</flux:badge>
                <flux:badge color="amber">{{ __('Needs review') }}: {{ $counts['needs_review'] }}</flux:badge>

                @if (! $imported && $counts['added'] > 0)
                    <flux:button variant="primary" icon="arrow-up-tray" class="ms-auto" wire:click="import" wire:loading.attr="disabled"
                        wire:confirm="{{ __('Add :count new songs to the catalog?', ['count' => $counts['added']]) }}">
                        {{ __('Import :count new songs', ['count' => $counts['added']]) }}
                    </flux:button>
                @endif
            </div>

            @foreach ([
                'needs_review' => __('Needs review (skipped)'),
                'added' => $imported ? __('Added') : __('New songs'),
                'in_catalog' => __('Already in the catalog'),
                'repeated' => __('Repeated in the file'),
            ] as $status => $heading)
                @if (($groups[$status] ?? collect())->isNotEmpty())
                    <div class="space-y-2" wire:key="import-group-{{ $status }}">
                        <flux:heading size="lg">{{ $heading }}</flux:heading>
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Line') }}</flux:table.column>
                                <flux:table.column>{{ __('Title') }}</flux:table.column>
                                <flux:table.column>{{ __('Composer') }}</flux:table.column>
                                <flux:table.column>{{ __('Arranger') }}</flux:table.column>
                                <flux:table.column>{{ __('Voicing') }}</flux:table.column>
                                <flux:table.column>{{ __('Note') }}</flux:table.column>
                            </flux:table.columns>
                            <flux:table.rows>
                                @foreach ($groups[$status] as $row)
                                    <flux:table.row wire:key="import-row-{{ $row['line'] }}">
                                        <flux:table.cell>{{ $row['line'] }}</flux:table.cell>
                                        <flux:table.cell class="whitespace-normal">
                                            {{ $row['title'] }}
                                            @if ($row['song_title_id'])
                                                <span class="text-xs text-zinc-500">#{{ $row['song_title_id'] }}</span>
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell class="whitespace-normal">{{ $row['composer'] }}</flux:table.cell>
                                        <flux:table.cell class="whitespace-normal">{{ $row['arranger'] }}</flux:table.cell>
                                        <flux:table.cell>{{ $row['voicing'] }}</flux:table.cell>
                                        <flux:table.cell class="whitespace-normal">{{ $row['note'] }}</flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </div>
                @endif
            @endforeach
        @endif
    </div>
</div>
