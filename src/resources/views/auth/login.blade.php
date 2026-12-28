<x-guest-layout>
    <x-auth-card>
        <x-slot name="logo">
            <a href="/">
                <x-application-logo class="text-ink-2 text-3xl" />
            </a>
        </x-slot>

        <h1 class="ls-auth-title">{{ __('Log in') }}</h1>
        <x-auth-session-status class="mb-4" :status="session('status')" />

        <!-- Validation Errors -->
        <x-auth-validation-errors class="mb-4" :errors="$errors" />

        <form method="POST" action="{{ route('login') }}">
            @csrf

            <!-- Email Address -->
            <div>
                <x-label for="email" value="邮箱" />

                <x-input id="email" type="email" name="email" autocomplete="email" :value="old('email')" required autofocus />
            </div>

            <!-- Password -->
            <div class="mt-4">
                <x-label for="password" :value="__('Password')" />

                <x-input id="password" class="block mt-1 w-full"
                                type="password"
                                name="password"
                                required autocomplete="current-password" />
            </div>

            <!-- Remember Me -->
            <div class="flex items-center justify-between gap-2 mt-4 text-sm">
                <label for="remember_me" class="inline-flex items-center">
                    <input id="remember_me" type="checkbox" class="rounded border-line-2 text-brand shadow-sm focus:border-brand focus:ring focus:ring-brand-soft focus:ring-opacity-50" name="remember">
                    <span class="ml-2 text-sm text-ink-2">{{ __('Remember me') }}</span>
                </label>
                @if (Route::has('password.request'))
                    <a href="{{ route('password.request') }}">{{ __('Forgot your password?') }}</a>
                @endif
            </div>

            <x-button class="w-full mt-6">{{ __('Log in') }}</x-button>
            @if(\App\Utils::config(\App\Enums\ConfigKey::IsEnableRegistration))
                <p class="text-center text-sm text-ink-2 mt-4">没有账号？<a href="{{ route('register') }}">注册</a></p>
            @endif
        </form>
    </x-auth-card>
</x-guest-layout>
