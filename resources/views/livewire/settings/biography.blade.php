<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout :heading="__('Biography')" :subheading="__('A professional biography written with AI from your concert programs and public sources. Edit it, update it, and choose who can see it.')">
        <div class="mt-6 space-y-6" @unless ($isImpersonating) wire:init="startInitialGeneration" @endunless>
            @if ($isImpersonating)
                <flux:callout icon="eye" color="amber" :heading="__('Read-only while impersonating')">
                    <flux:callout.text>{{ __('Biographies are not created or changed while you are signed in as another user.') }}</flux:callout.text>
                </flux:callout>
            @endif

            @if ($generationError)
                <flux:callout icon="exclamation-triangle" color="red">
                    <flux:callout.text>{{ $generationError }}</flux:callout.text>
                </flux:callout>
            @endif

            @if ($generating)
                <div wire:poll.3s="checkGenerationStatus" class="flex items-center gap-3 rounded-xl border border-zinc-200 px-4 py-3 text-sm text-zinc-600 dark:border-zinc-700 dark:text-zinc-400">
                    <flux:icon.loading variant="mini" />
                    <span>{{ $biography ? __('Writing an updated biography… this can take up to a minute.') : __('Writing your biography… this can take up to a minute.') }}</span>
                </div>
            @endif

            @if ($biography)
                @include('partials.biography-meta', ['biography' => $biography])

                @if ($editing)
                    <form wire:submit="save" class="space-y-4">
                        <flux:field>
                            <flux:label class="sr-only">{{ __('Biography') }}</flux:label>
                            <flux:editor wire:model="content" toolbar="bold italic underline | bullet ordered | link ~ undo redo" />
                            <flux:error name="content" />
                        </flux:field>

                        <div class="flex gap-2">
                            <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
                            <flux:button type="button" variant="ghost" wire:click="cancelEdit">{{ __('Cancel') }}</flux:button>
                        </div>
                    </form>
                @else
                    <div class="space-y-3 text-zinc-700 dark:text-zinc-300 [&_a]:underline [&_ol]:list-decimal [&_ol]:ps-5 [&_ul]:list-disc [&_ul]:ps-5" data-test="biography-content">
                        {!! $biography->content !!}
                    </div>

                    <div class="flex flex-wrap gap-2">
                        @unless ($isImpersonating)
                            <flux:button icon="pencil-square" wire:click="edit" :disabled="$generating">{{ __('Edit') }}</flux:button>

                            <flux:modal.trigger name="confirm-regenerate">
                                <flux:button icon="sparkles" :disabled="$generating">{{ __('Update with AI') }}</flux:button>
                            </flux:modal.trigger>

                            @if ($hasRevision)
                                <flux:modal.trigger name="confirm-restore">
                                    <flux:button icon="arrow-uturn-left" variant="ghost" :disabled="$generating">{{ __('Restore previous version') }}</flux:button>
                                </flux:modal.trigger>
                            @endif
                        @endunless

                        <flux:button icon="arrow-down-tray" variant="ghost" :href="route('biography.pdf')">{{ __('Download PDF') }}</flux:button>
                    </div>
                @endif

                <flux:separator variant="subtle" />

                <flux:radio.group wire:model.live="visibility" :label="__('Who can see your biography')" :disabled="$isImpersonating">
                    <flux:radio value="private" :label="__('Only me')" :description="__('Nobody else can read it.')" />
                    <flux:radio value="members" :label="__('ChoirTrends members')" :description="__('Other signed-in directors can open it from an About the Director button on the Programs page.')" />
                </flux:radio.group>

                @if ($visibility === 'members' && $hidesNameOrSchool)
                    <flux:callout icon="information-circle" color="amber">
                        <flux:callout.text>{{ __('Your name or school is hidden on programs (see Profile), so other directors will not see an About the Director button. Your biography would show both.') }}</flux:callout.text>
                    </flux:callout>
                @endif
            @elseif (! $generating && $isImpersonating)
                <flux:text>{{ __('This user does not have a biography yet.') }}</flux:text>
            @elseif (! $generating && ! $generationError)
                <flux:text>{{ __('Getting your biography ready…') }}</flux:text>
            @endif

            @if (! $biography && $generationError && ! $isImpersonating)
                <flux:button icon="sparkles" wire:click="startInitialGeneration">{{ __('Try again') }}</flux:button>
            @endif
        </div>

        <flux:modal name="confirm-regenerate" class="max-w-md">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Update your biography with AI?') }}</flux:heading>
                    <flux:text class="mt-2">
                        @if ($biography?->isUserEdited())
                            {{ __('Your edits will be replaced by a new AI version. Your current text is kept, so you can restore it afterwards.') }}
                        @else
                            {{ __('A new AI version will replace the current one. The current text is kept, so you can restore it afterwards.') }}
                        @endif
                    </flux:text>
                </div>
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="regenerate">{{ __('Update') }}</flux:button>
                </div>
            </div>
        </flux:modal>

        <flux:modal name="confirm-restore" class="max-w-md">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Restore the previous version?') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('The biography you see now will be replaced by the version before the last AI update.') }}</flux:text>
                </div>
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="restorePrevious">{{ __('Restore') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    </x-settings.layout>
</section>
