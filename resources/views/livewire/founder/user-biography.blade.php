<div>
    <div class="mx-auto max-w-2xl space-y-6">
        <div>
            <flux:heading size="xl">{{ __('User Biography') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Read a director\'s biography. If they have none yet, an AI preview is written for you to read; it is not saved.') }}</flux:text>
        </div>

        <div class="relative">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="magnifying-glass"
                :placeholder="__('Search by name or email…')"
                autocomplete="off"
                autofocus
            />

            @if ($matches->isNotEmpty())
                <div class="mt-2 divide-y divide-zinc-200 overflow-hidden rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                    @foreach ($matches as $match)
                        <button
                            type="button"
                            wire:key="biography-user-{{ $match->id }}"
                            wire:click="selectUser({{ $match->id }})"
                            class="block w-full px-4 py-2 text-start text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800"
                        >
                            <span class="font-medium text-zinc-800 dark:text-zinc-100">{{ $match->alpha_name }}</span>
                            <span class="text-zinc-500 dark:text-zinc-400">({{ $match->email }})</span>
                        </button>
                    @endforeach
                </div>
            @elseif (mb_strlen(trim($search)) >= 2)
                <flux:text class="mt-2">{{ __('No users match that search.') }}</flux:text>
            @endif
        </div>

        @if ($selectedUser)
            <flux:card class="space-y-4">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <flux:heading size="lg">{{ $selectedUser->name }}</flux:heading>
                        <flux:text size="sm">{{ $selectedUser->email }}</flux:text>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearSelection">{{ __('Clear') }}</flux:button>
                </div>

                @if ($biography)
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        @include('partials.biography-meta', ['biography' => $biography])
                        <flux:button size="sm" icon="arrow-down-tray" variant="ghost" :href="route('founder.userBiography.pdf', $selectedUser)">{{ __('Download PDF') }}</flux:button>
                    </div>

                    <div class="space-y-3 text-zinc-700 dark:text-zinc-300 [&_a]:underline [&_ol]:list-decimal [&_ol]:ps-5 [&_ul]:list-disc [&_ul]:ps-5" data-test="biography-content">
                        {!! $biography->content !!}
                    </div>
                @elseif ($generating || ($preview['status'] ?? null) === 'pending')
                    <div wire:poll.3s="checkPreviewStatus" class="flex items-center gap-3 rounded-xl border border-zinc-200 px-4 py-3 text-sm text-zinc-600 dark:border-zinc-700 dark:text-zinc-400">
                        <flux:icon.loading variant="mini" />
                        <span>{{ __('No saved biography. Writing an AI preview… this can take up to a minute.') }}</span>
                    </div>
                @elseif (($preview['status'] ?? null) === 'completed')
                    <flux:callout icon="information-circle" color="amber" :heading="__('Preview only — not saved')">
                        <flux:callout.text>{{ __('This user has no biography. This AI version is shown to you only and is not saved to their account.') }}</flux:callout.text>
                    </flux:callout>

                    <div class="space-y-3 text-zinc-700 dark:text-zinc-300" data-test="biography-preview">
                        {!! $preview['content'] ?? '' !!}
                    </div>
                @elseif (($preview['status'] ?? null) === 'failed')
                    <flux:callout icon="exclamation-triangle" color="red">
                        <flux:callout.text>{{ __('The AI preview could not be written.') }}</flux:callout.text>
                    </flux:callout>
                    <flux:button icon="arrow-path" wire:click="retryPreview">{{ __('Try again') }}</flux:button>
                @else
                    <flux:text>{{ __('This user does not have a biography yet.') }}</flux:text>
                    <flux:button icon="sparkles" wire:click="retryPreview">{{ __('Write an AI preview') }}</flux:button>
                @endif
            </flux:card>
        @endif
    </div>
</div>
