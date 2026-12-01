<x-layouts.auth>
    <div class="flex flex-col gap-6">
        <div class="flex justify-center">
            <img src="{{ asset('favicon.svg') }}" alt="{{ config('app.name') }}" class="size-16" />
        </div>

        <x-auth-header :title="__('Create an account')" :description="__('Enter your details below to create your account')" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('register.store') }}" class="flex flex-col gap-6"
              onsubmit="this.querySelector('#register-viewport-field').value = window.innerWidth + 'x' + window.innerHeight">
            @csrf
            <x-honeypot />

            <!-- Name -->
            <flux:input
                name="name"
                :label="__('Name')"
                :value="old('name')"
                type="text"
                required
                autofocus
                autocomplete="name"
                :placeholder="__('Full name')"
            />

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="__('Email address')"
                :value="old('email')"
                type="email"
                required
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Password')"
                viewable
            />

            <!-- Confirm Password -->
            <flux:input
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Confirm password')"
                viewable
            />

            <!-- What brought you here? -->
            <flux:textarea
                name="referral_detail"
                :label="__('What were you doing that brought you to the site today?')"
                rows="2"
                maxlength="255"
                required
                :placeholder="__('e.g. Looking for SSA repertoire for my spring concert')"
            >{{ old('referral_detail') }}</flux:textarea>

            <input type="hidden" name="viewport" id="register-viewport-field">

            {{-- Cloudflare Turnstile widget (explicit render so it works after wire:navigate) --}}
            <div class="flex flex-col items-center gap-2">
                <div id="register-turnstile" data-sitekey="{{ config('services.turnstile.site_key') }}"></div>
                @error('cf-turnstile-response')
                    <flux:text class="text-sm text-red-600 dark:text-red-400">{{ $message }}</flux:text>
                @enderror
            </div>

            <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                {{ __('A verification email will be sent to the address above. If it has not appeared within five minutes, please check your junk or spam folder.') }}
            </flux:text>

            <div class="flex items-center justify-end">
                <flux:button type="submit" variant="primary" class="w-full">
                    {{ __('Create account') }}
                </flux:button>
            </div>
        </form>

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-zinc-600 dark:text-zinc-400">
            <span>{{ __('Already have an account?') }}</span>
            <flux:link :href="route('login')" wire:navigate>{{ __('Log in') }}</flux:link>
        </div>

        <script>
            window.renderRegisterTurnstile = function () {
                const el = document.getElementById('register-turnstile');

                if (el && window.turnstile && ! el.dataset.rendered) {
                    el.dataset.rendered = '1';
                    window.turnstile.render(el, { sitekey: el.dataset.sitekey });
                }
            };

            window.renderRegisterTurnstile();
        </script>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=renderRegisterTurnstile" async defer data-navigate-once></script>
    </div>
</x-layouts.auth>
