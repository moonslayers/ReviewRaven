<x-layouts::app :title="__('Dashboard')">
    <div class="flex h-full w-full flex-1 flex-col gap-4 rounded-xl">
        @php
            $activeRepos = \App\Models\Repository::where('is_active', true)->count();
            $latestRuns = \App\Models\ReviewRun::latest()->take(5)->get();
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
            <a href="{{ route('review-history.index') }}" wire:navigate class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700 hover:bg-neutral-50 dark:hover:bg-neutral-800">
                <div class="font-medium">{{ __('Historial') }}</div>
            </a>
        </div>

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