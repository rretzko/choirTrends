<div class="flex flex-wrap items-center gap-2">
    @if ($biography->isUserEdited())
        <flux:badge size="sm" color="blue" icon="pencil-square">{{ __('Edited by you') }}</flux:badge>
    @else
        <flux:badge size="sm" color="violet" icon="sparkles">{{ __('AI generated') }}</flux:badge>
    @endif

    <flux:badge size="sm" :color="$biography->visibility === \App\Enums\BiographyVisibility::Members ? 'green' : 'zinc'" :icon="$biography->visibility === \App\Enums\BiographyVisibility::Members ? 'users' : 'lock-closed'">
        {{ $biography->visibility === \App\Enums\BiographyVisibility::Members ? __('Visible to members') : __('Private') }}
    </flux:badge>

    @if ($biography->displayTimestamp())
        <flux:text size="sm">
            {{ __($biography->timestampLabel()) }}: {{ $biography->displayTimestamp()->timezone(config('app.timezone'))->format('M j, Y g:i A') }}
        </flux:text>
    @endif
</div>
