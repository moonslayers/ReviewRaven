<x-layouts::app :title="__('Dashboard')">
    <div class="flex h-full w-full flex-1 flex-col gap-4 rounded-xl">
        @php
            $activeRepos = \App\Models\Repository::where('is_active', true)->count();
            $latestRuns = \App\Models\ReviewRun::latest()->take(5)->get();
            $runsCount = \App\Models\ReviewRun::count();
        @endphp

        <div class="grid auto-rows-min gap-4 md:grid-cols-4">
            <a href="{{ route('github-connections.index') }}" wire:navigate class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700 hover:bg-neutral-50 dark:hover:bg-neutral-800">
                <div class="font-medium">{{ __('Conexiones GitHub') }}</div>
            </a>
            <a href="{{ route('repositories.index') }}" wire:navigate class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700 hover:bg-neutral-50 dark:hover:bg-neutral-800">
                <div class="font-medium">{{ __('Repositorios') }}</div>
                <div class="text-sm text-neutral-500">{{ $activeRepos }} {{ __('activos') }}</div>
            </a>
            <a href="{{ route('ai-providers.edit') }}" wire:navigate class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700 hover:bg-neutral-50 dark:hover:bg-neutral-800">
                <div class="font-medium">{{ __('Proveedores IA') }}</div>
            </a>
            <a href="{{ route('agent-settings.edit') }}" wire:navigate class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700 hover:bg-neutral-50 dark:hover:bg-neutral-800">
                <div class="font-medium">{{ __('Agent Settings') }}</div>
            </a>
            <a href="{{ route('review-history.index') }}" wire:navigate class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700 hover:bg-neutral-50 dark:hover:bg-neutral-800">
                <div class="font-medium">{{ __('Review History') }}</div>
            </a>
        </div>

        <a href="{{ route('review-history.index') }}" wire:navigate class="flex items-center justify-between rounded-xl border border-neutral-200 p-6 dark:border-neutral-700 hover:bg-neutral-50 dark:hover:bg-neutral-800">
            <div class="flex items-center gap-3">
                <flux:icon.clock class="size-8 text-neutral-500" />
                <div>
                    <div class="text-lg font-semibold">{{ __('Review History') }}</div>
                    <div class="text-sm text-neutral-500">{{ __('Consulta todas las revisiones ejecutadas') }}</div>
                </div>
            </div>
            <div class="text-end">
                <div class="text-2xl font-bold">{{ $runsCount }}</div>
                <div class="text-sm text-neutral-500">{{ __('runs totales') }}</div>
            </div>
        </a>

        <div class="relative h-full flex-1 overflow-hidden rounded-xl border border-neutral-200 dark:border-neutral-700 p-4">
            <h3 class="font-medium mb-2">{{ __('Últimos runs') }}</h3>
            @if ($latestRuns->isEmpty())
                <p class="text-sm text-neutral-500">{{ __('Sin actividad reciente') }}</p>
            @else
                <ul class="space-y-1 text-sm">
                    @foreach ($latestRuns as $run)
                        <li>{{ $run->created_at?->diffForHumans() }} — {{ $run->status ?? '' }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-layouts::app>