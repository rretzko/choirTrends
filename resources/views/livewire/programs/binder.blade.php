<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="space-y-1">
            <flux:heading size="xl">{{ __('Your Binder') }}</flux:heading>
            <flux:text>{{ __('Page through the programs you have added, most recent first. Only you can see your binder.') }}</flux:text>
        </div>
        <flux:button :href="route('programs.index')" size="sm" icon="arrow-left" wire:navigate>{{ __('Programs') }}</flux:button>
    </div>

    @if ($pages->isEmpty())
        <div class="rounded-xl border border-neutral-200 bg-white px-6 py-12 text-center dark:border-neutral-700 dark:bg-neutral-900">
            <flux:icon name="book-open" class="mx-auto mb-3 size-10 text-neutral-300 dark:text-neutral-600" />
            <flux:heading>{{ __('Your binder is empty') }}</flux:heading>
            <flux:text class="mt-1 mb-4">{{ __('Add a concert program and it becomes the first page.') }}</flux:text>
            <flux:button :href="route('addProgram')" variant="primary" size="sm" icon="plus">{{ __('Add Program') }}</flux:button>
        </div>
    @else
        <div
            x-data="{
                page: 0,
                last: {{ $pages->count() }},
                tabStarts: {{ Js::from($tabs->keys()->map(fn (int $index): int => $index + 1)->values()) }},
                forward: true,
                touch: null,
                init() {
                    const match = window.location.hash.match(/^#page-(\d+)$/);
                    if (match) { this.page = Math.min(Number(match[1]), this.last); this.showTab(); }
                },
                go(target) {
                    target = Math.max(0, Math.min(this.last, target));
                    if (target === this.page) { return; }
                    this.forward = target > this.page;
                    this.page = target;
                    window.history.replaceState(window.history.state, '', target === 0 ? window.location.pathname : '#page-' + target);
                    this.showTab();
                },
                showTab() {
                    this.$nextTick(() => this.$refs.tabs.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }));
                },
                key(event, step) {
                    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) { return; }
                    if (event.target.closest('input, textarea, select, dialog, [role=menu], [contenteditable]')) { return; }
                    this.go(this.page + step);
                },
                swipe(event) {
                    if (! this.touch) { return; }
                    const x = event.changedTouches[0].clientX - this.touch.x;
                    const y = event.changedTouches[0].clientY - this.touch.y;
                    this.touch = null;
                    if (Math.abs(x) > 50 && Math.abs(x) > Math.abs(y) * 2) { this.go(this.page + (x < 0 ? 1 : -1)); }
                },
                isTab(index) {
                    return this.page >= this.tabStarts[index] && (index + 1 >= this.tabStarts.length || this.page < this.tabStarts[index + 1]);
                },
            }"
            x-on:keydown.left.window="key($event, -1)"
            x-on:keydown.right.window="key($event, 1)"
            class="mx-auto max-w-4xl space-y-4"
        >
            <div class="flex items-center justify-between gap-4">
                <flux:button x-on:click="go(page - 1)" x-bind:disabled="page === 0" icon="chevron-left">{{ __('Previous') }}</flux:button>
                <p class="text-sm tabular-nums text-neutral-600 dark:text-neutral-400" aria-live="polite">
                    <span x-show="page === 0">{{ __('Cover') }}</span>
                    <span x-show="page > 0" x-cloak>{{ __('Page') }} <span x-text="page"></span> {{ __('of') }} {{ $pages->count() }}</span>
                </p>
                <flux:button x-on:click="go(page + 1)" x-bind:disabled="page === last" icon:trailing="chevron-right">{{ __('Next') }}</flux:button>
            </div>

            <div class="flex flex-col lg:flex-row lg:items-start">
                <nav x-ref="tabs" aria-label="{{ __('School years') }}" class="flex gap-1 overflow-x-auto px-4 lg:order-last lg:max-h-[36rem] lg:flex-col lg:overflow-y-auto lg:px-0 lg:py-6">
                    @foreach ($tabs as $schoolYear)
                        <button
                            type="button"
                            x-on:click="go(tabStarts[{{ $loop->index }}])"
                            x-bind:aria-current="isTab({{ $loop->index }}) ? 'true' : null"
                            x-bind:class="isTab({{ $loop->index }})
                                ? 'bg-sky-700 text-white dark:bg-sky-600'
                                : 'bg-sky-100 text-sky-900 hover:bg-sky-200 dark:bg-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-600'"
                            class="shrink-0 cursor-pointer rounded-t-lg px-3 py-2 text-sm font-medium tabular-nums transition-colors lg:rounded-t-none lg:rounded-r-lg"
                        >{{ $schoolYear }}</button>
                    @endforeach
                </nav>

                <div
                    class="relative min-h-[36rem] min-w-0 flex-1 overflow-hidden rounded-xl border border-neutral-300 bg-white shadow-lg dark:border-neutral-600 dark:bg-neutral-900"
                    x-on:touchstart.passive="touch = { x: $event.touches[0].clientX, y: $event.touches[0].clientY }"
                    x-on:touchend.passive="swipe($event)"
                >
                    <div class="absolute inset-y-0 start-0 z-10 flex w-10 flex-col items-center justify-around border-e border-neutral-200 bg-neutral-100 py-12 sm:w-14 dark:border-neutral-700 dark:bg-neutral-800" aria-hidden="true">
                        @foreach (range(1, 3) as $ring)
                            <span class="size-5 rounded-full border-4 border-neutral-400 bg-blue-100 dark:border-neutral-500 dark:bg-zinc-800"></span>
                        @endforeach
                    </div>

                    <section
                        x-show="page === 0"
                        x-bind:class="forward ? 'motion-safe:animate-binder-next' : 'motion-safe:animate-binder-previous'"
                        class="flex min-h-[36rem] flex-col items-center justify-center gap-4 bg-sky-800 py-12 ps-16 pe-6 text-center text-white sm:ps-24 sm:pe-10"
                    >
                        <h2 class="text-3xl font-semibold text-balance">{{ auth()->user()->name }}</h2>
                        @if ($schoolNames->count() <= 3)
                            @foreach ($schoolNames as $schoolName)
                                <p class="text-lg text-sky-100">{{ $schoolName }}</p>
                            @endforeach
                        @else
                            <p class="text-lg text-sky-100">{{ __(':count schools and organizations', ['count' => $schoolNames->count()]) }}</p>
                        @endif
                        <p class="text-sky-100">
                            {{ trans_choice(':count concert|:count concerts', $programCount) }},
                            {{ $tabs->count() > 1 ? $tabs->last().' '.__('to').' '.$tabs->first() : $tabs->first() }}
                        </p>
                        <button type="button" x-on:click="go(1)" class="mt-4 cursor-pointer rounded-lg bg-white px-4 py-2 text-sm font-medium text-sky-900 hover:bg-sky-100">{{ __('Open binder') }}</button>
                    </section>

                    @foreach ($pages as $page)
                        <section
                            wire:key="binder-page-{{ $loop->iteration }}"
                            x-show="page === {{ $loop->iteration }}"
                            x-cloak
                            x-bind:class="forward ? 'motion-safe:animate-binder-next' : 'motion-safe:animate-binder-previous'"
                            class="space-y-6 py-8 ps-14 pe-4 sm:ps-22 sm:pe-10"
                        >
                            <header class="flex items-start justify-between gap-4 border-b border-neutral-200 pb-4 dark:border-neutral-700">
                                <div class="min-w-0 space-y-1">
                                    <flux:heading size="xl" level="2">{{ $page->program->event_name }}</flux:heading>
                                    <flux:text>{{ $page->program->event_date->format('F j, Y') }}</flux:text>
                                    @if ($page->program->school)
                                        <flux:text>{{ $page->program->school->school_name }}</flux:text>
                                    @endif
                                    @if ($page->program->director_name)
                                        <flux:text>{{ __('Directed by :name', ['name' => $page->program->director_name]) }}</flux:text>
                                    @endif
                                    @if ($page->partCount > 1)
                                        <flux:text size="sm">{{ __('Part :part of :total', ['part' => $page->part, 'total' => $page->partCount]) }}</flux:text>
                                    @endif
                                </div>
                                <flux:button :href="route('programs.edit', $page->program)" size="sm" variant="ghost" icon="pencil" :aria-label="__('Edit this program')" wire:navigate />
                            </header>

                            @forelse ($page->sections as $section)
                                <div class="space-y-2">
                                    @if ($section['ensemble'])
                                        <div>
                                            <flux:heading size="lg" level="3" class="font-semibold! underline decoration-neutral-400 underline-offset-4 dark:decoration-neutral-500">{{ $section['ensemble'] }}{{ $section['continued'] ? ' '.__('(continued)') : '' }}</flux:heading>
                                            @if ($section['director'] && $section['director'] !== $page->program->director_name)
                                                <flux:text size="sm">{{ __('Directed by :name', ['name' => $section['director']]) }}</flux:text>
                                            @endif
                                        </div>
                                    @endif
                                    <ul @class(['space-y-2', 'ps-6' => $section['ensemble']])>
                                        @foreach ($section['songs'] as $song)
                                            <li class="flex flex-col sm:flex-row sm:items-baseline sm:justify-between sm:gap-6">
                                                <span class="text-sm text-neutral-800 dark:text-neutral-200">{{ $song['title'] }}</span>
                                                @if ($song['credit'] !== '')
                                                    <span class="text-sm text-neutral-600 sm:text-end dark:text-neutral-400">{{ $song['credit'] }}</span>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @empty
                                <flux:text>{{ __('No songs have been added to this program yet.') }}</flux:text>
                            @endforelse
                        </section>
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</div>
