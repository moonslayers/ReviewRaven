<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white text-zinc-900 antialiased dark:bg-linear-to-b dark:from-neutral-950 dark:to-neutral-900 dark:text-zinc-100">
        <div class="mx-auto flex min-h-svh w-full max-w-5xl flex-col px-6 py-6 lg:px-10">
            <header class="flex items-center justify-between gap-4">
                <a href="{{ route('home') }}" class="flex items-center gap-2 font-medium">
                    <span class="flex size-8 items-center justify-center rounded-md bg-zinc-900 text-white dark:bg-white dark:text-zinc-900">
                        <x-app-logo-icon class="size-5 fill-current" />
                    </span>
                    <span>{{ config('app.name', 'ReviewRaven') }}</span>
                </a>

                <nav class="flex items-center gap-2">
                    @auth
                        <flux:button :href="route('dashboard')" variant="primary" size="sm">
                            {{ __('Dashboard') }}
                        </flux:button>
                    @else
                        @if (Route::has('login'))
                            <flux:button :href="route('login')" variant="ghost" size="sm">
                                {{ __('Log in') }}
                            </flux:button>
                        @endif
                    @endauth
                </nav>
            </header>

            <main class="flex flex-1 flex-col items-center justify-center gap-12 py-16">
                <div class="space-y-5 text-center">
                    <flux:badge color="zinc" icon="sparkles">{{ __('AI pull request reviews') }}</flux:badge>

                    <h1 class="mx-auto max-w-2xl text-4xl font-semibold tracking-tight sm:text-5xl">
                        {{ __('Code reviews that read like a senior engineer wrote them') }}
                    </h1>

                    <p class="mx-auto max-w-xl text-base text-zinc-600 dark:text-zinc-400">
                        {{ __('ReviewRaven reviews your pull requests, ranks findings by severity, and publishes comments right where they matter.') }}
                    </p>

                    <div class="flex flex-wrap items-center justify-center gap-3 pt-2">
                        @auth
                            <flux:button :href="route('dashboard')" variant="primary" icon:trailing="arrow-right">
                                {{ __('Go to dashboard') }}
                            </flux:button>
                        @else
                            @if (Route::has('login'))
                                <flux:button :href="route('login')" variant="primary" icon:trailing="arrow-right">
                                    {{ __('Log in') }}
                                </flux:button>
                            @endif
                        @endauth
                    </div>
                </div>

                <div class="grid w-full gap-4 text-start sm:grid-cols-3">
                    <flux:card class="space-y-2">
                        <flux:icon.bolt class="size-5 text-zinc-500 dark:text-zinc-400" />
                        <flux:heading size="lg">{{ __('Severity aware') }}</flux:heading>
                        <flux:text size="sm">{{ __('Findings are ranked so the important ones never get lost in the noise.') }}</flux:text>
                    </flux:card>

                    <flux:card class="space-y-2">
                        <flux:icon.chat-bubble-left-right class="size-5 text-zinc-500 dark:text-zinc-400" />
                        <flux:heading size="lg">{{ __('Inline comments') }}</flux:heading>
                        <flux:text size="sm">{{ __('Feedback lands directly on the changed lines of your pull request.') }}</flux:text>
                    </flux:card>

                    <flux:card class="space-y-2">
                        <flux:icon.adjustments-horizontal class="size-5 text-zinc-500 dark:text-zinc-400" />
                        <flux:heading size="lg">{{ __('Your rules') }}</flux:heading>
                        <flux:text size="sm">{{ __('Bring your own provider and teach the reviewer your conventions.') }}</flux:text>
                    </flux:card>
                </div>
            </main>

            <footer class="flex flex-wrap items-center justify-between gap-2 border-t border-zinc-200 pt-4 text-sm text-zinc-500 dark:border-zinc-800 dark:text-zinc-400">
                <span>{{ config('app.name', 'ReviewRaven') }}</span>
                <span>{{ __('Built with Laravel and Livewire') }}</span>
            </footer>
        </div>

        @fluxScripts
    </body>
</html>
