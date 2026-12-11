<?php

use App\Models\Repository;
use App\Models\ReviewRun;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] #[Lazy] class extends Component
{
    /**
     * Skeleton shown while the live dashboard streams in.
     */
    public function placeholder(): string
    {
        return <<<'HTML'
        <div class="w-full space-y-6" aria-busy="true">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-2">
                    <flux:skeleton class="h-7 w-44" animate="pulse" />
                    <flux:skeleton class="h-4 w-80 max-w-full" animate="pulse" />
                </div>
                <div class="flex gap-2">
                    <flux:skeleton class="h-8 w-28 rounded-lg" animate="pulse" />
                    <flux:skeleton class="h-8 w-36 rounded-lg" animate="pulse" />
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <x-ui.skeleton-card :lines="2" />
                <x-ui.skeleton-card :lines="2" />
                <x-ui.skeleton-card :lines="2" />
                <x-ui.skeleton-card :lines="2" />
            </div>

            <div class="space-y-4">
                <flux:skeleton class="h-5 w-36" animate="pulse" />
                <x-ui.skeleton-table :rows="5" :columns="5" />
            </div>
        </div>
        HTML;
    }

    /**
     * Re-render with fresh data. Called by the poll while runs are active.
     */
    public function refresh(): void
    {
        //
    }

    /**
     * @return array{repositories: int, runs: int, failed: int, active: int, last_24h: int}
     */
    public function stats(): array
    {
        $userId = auth()->id();

        $runStats = ReviewRun::query()
            ->whereHas('pullRequest.repository.githubConnection', fn ($query) => $query->where('user_id', $userId))
            ->selectRaw('count(*) as runs')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as failed', ['failed'])
            ->selectRaw('sum(case when status in (?, ?) then 1 else 0 end) as active', ['pending', 'running'])
            ->selectRaw('sum(case when created_at >= ? then 1 else 0 end) as last_24h', [now()->subDay()])
            ->first();

        return [
            'repositories' => Repository::query()
                ->where('is_active', true)
                ->whereHas('githubConnection', fn ($query) => $query->where('user_id', $userId))
                ->count(),
            'runs' => (int) $runStats->runs,
            'failed' => (int) $runStats->failed,
            'active' => (int) $runStats->active,
            'last_24h' => (int) $runStats->last_24h,
        ];
    }

    /**
     * @return Collection<int, ReviewRun>
     */
    public function latestRuns(): Collection
    {
        return ReviewRun::query()
            ->with(['pullRequest.repository', 'aiProvider'])
            ->whereHas('pullRequest.repository.githubConnection', fn ($query) => $query->where('user_id', auth()->id()))
            ->latest('id')
            ->take(8)
            ->get();
    }
}; ?>

<section class="w-full space-y-6">
    <x-ui.page-header
        :title="__('Dashboard')"
        :description="__('Estado en vivo de tus repositorios y revisiones. Se actualiza solo mientras hay runs en curso.')"
    >
        <x-slot:actions>
            <flux:button
                size="sm"
                icon="arrow-path"
                wire:click="refresh"
                wire:loading.attr="disabled"
                wire:target="refresh"
            >
                {{ __('Actualizar') }}
            </flux:button>

            <flux:button
                size="sm"
                variant="primary"
                icon="clock"
                :href="route('review-history.index')"
                wire:navigate
            >
                {{ __('Review History') }}
            </flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    @php
        $stats = $this->stats();
        $latestRuns = $this->latestRuns();
        $isLive = $stats['active'] > 0;
    @endphp

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <a
            href="{{ route('repositories.index') }}"
            wire:navigate
            class="block rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
        >
            <x-ui.stat-card
                :label="__('Repositorios activos')"
                :value="$stats['repositories']"
                :hint="__('Con polling activo')"
                icon="folder-git-2"
                class="h-full transition-colors hover:bg-zinc-50 dark:hover:bg-zinc-800/60"
            />
        </a>

        <a
            href="{{ route('review-history.index') }}"
            wire:navigate
            class="block rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-500"
        >
            <x-ui.stat-card
                :label="__('Runs totales')"
                :value="$stats['runs']"
                :hint="__(':n en las últimas 24 h', ['n' => $stats['last_24h']])"
                icon="clock"
                class="h-full transition-colors hover:bg-zinc-50 dark:hover:bg-zinc-800/60"
            />
        </a>

        <x-ui.stat-card
            :label="__('Fallidos')"
            :value="$stats['failed']"
            :hint="__('Requieren atención')"
            icon="exclamation-triangle"
            class="h-full"
        />

        <x-ui.stat-card
            :label="__('En curso')"
            :value="$stats['active']"
            :hint="$isLive ? __('Actualizando cada 5 s') : __('Sin actividad en vivo')"
            icon="arrow-path"
            class="h-full"
        />
    </div>

    <x-ui.section
        :title="__('Últimos runs')"
        :description="__('Los runs más recientes de tus repositorios.')"
    >
        <x-slot:actions>
            @if ($isLive)
                <span class="inline-flex items-center gap-2 text-sm text-zinc-500 dark:text-zinc-400">
                    <span class="relative flex size-2" aria-hidden="true">
                        <span class="absolute inline-flex size-full animate-ping rounded-full bg-emerald-400 opacity-75"></span>
                        <span class="relative inline-flex size-2 rounded-full bg-emerald-500"></span>
                    </span>

                    {{ __('En vivo') }}
                </span>
            @endif

            <flux:button size="sm" variant="ghost" icon="clock" :href="route('review-history.index')" wire:navigate>
                {{ __('Ver historial') }}
            </flux:button>
        </x-slot:actions>

        <div class="space-y-4" @if ($isLive) wire:poll.visible.5s="refresh" @endif>
            <div
                class="h-0.5 overflow-hidden rounded-full"
                wire:loading.class="bg-zinc-100 dark:bg-zinc-800"
                wire:target="refresh"
                aria-hidden="true"
            >
                <div
                    class="h-full w-1/3 animate-pulse rounded-full bg-zinc-400 opacity-0 dark:bg-zinc-500"
                    wire:loading.class="opacity-100"
                    wire:target="refresh"
                ></div>
            </div>

            @if ($latestRuns->isEmpty())
                <x-ui.empty-state
                    icon="inbox"
                    :title="__('Sin actividad reciente')"
                    :description="__('Cuando tus repositorios ejecuten revisiones, aparecerán aquí en vivo.')"
                    compact
                >
                    <flux:button size="sm" :href="route('repositories.index')" wire:navigate>
                        {{ __('Ver repositorios') }}
                    </flux:button>
                </x-ui.empty-state>
            @else
                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Pull request') }}</flux:table.column>
                            <flux:table.column>{{ __('Estado') }}</flux:table.column>
                            <flux:table.column>{{ __('Proveedor') }}</flux:table.column>
                            <flux:table.column>{{ __('Tokens') }}</flux:table.column>
                            <flux:table.column>{{ __('Coste') }}</flux:table.column>
                            <flux:table.column>{{ __('Duración') }}</flux:table.column>
                            <flux:table.column>{{ __('Inicio') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($latestRuns as $run)
                                <flux:table.row wire:key="run-{{ $run->id }}">
                                    <flux:table.cell variant="strong">
                                        @if ($run->pullRequest?->repository)
                                            <a
                                                href="https://github.com/{{ $run->pullRequest->repository->full_name }}/pull/{{ $run->pullRequest->number }}"
                                                target="_blank"
                                                rel="noopener"
                                                class="hover:underline"
                                            >
                                                {{ $run->pullRequest->repository->full_name }} #{{ $run->pullRequest->number }}
                                            </a>
                                        @else
                                            {{ __('Pull request eliminado') }}
                                        @endif
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        <x-ui.status-badge :status="$run->status" />
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        <div class="flex flex-col">
                                            <span>{{ $run->aiProvider?->name ?? '—' }}</span>
                                            @if ($run->model)
                                                <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ $run->model }}</span>
                                            @endif
                                        </div>
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        <x-format.tokens :input="$run->tokens_in" :output="$run->tokens_out" />
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        <x-format.cost :value="$run->cost_estimate" />
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        <x-format.duration :from="$run->started_at" :to="$run->finished_at" />
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        <x-format.time-ago :value="$run->started_at ?? $run->created_at" />
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        </div>
    </x-ui.section>
</section>
