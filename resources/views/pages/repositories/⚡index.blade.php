<?php

use App\Jobs\PollRepositoryJob;
use App\Models\AgentSetting;
use App\Models\AiProvider;
use App\Models\GithubConnection;
use App\Models\Repository;
use App\Services\GitHub\GithubConnectionService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Repositories')] class extends Component
{
    use WithPagination;

    public ?int $connectionId = null;

    public string $search = '';

    public string $statusFilter = '';

    public ?int $connectionFilter = null;

    public function mount(): void
    {
        $this->connectionId = GithubConnection::query()
            ->where('user_id', Auth::id())
            ->where('is_active', true)
            ->value('id');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedConnectionFilter(): void
    {
        $this->resetPage();
    }

    public function import(GithubConnectionService $service): void
    {
        $this->validate([
            'connectionId' => ['required', 'integer', Rule::exists('github_connections', 'id')->where('user_id', Auth::id())],
        ]);

        $connection = GithubConnection::query()->where('id', $this->connectionId)->where('user_id', Auth::id())->firstOrFail();
        $this->authorize('update', $connection);

        try {
            $imported = $service->importRepositories($connection);
        } catch (\Throwable $exception) {
            report($exception);

            Flux::toast(variant: 'danger', text: __('Could not import repositories. Check that the connection token is still valid.'));

            return;
        }

        Flux::toast(
            variant: 'success',
            text: trans_choice('Imported :count repository.|Imported :count repositories.', $imported, ['count' => $imported]),
        );
    }

    public function toggle(int $id): void
    {
        $repository = $this->findRepository($id);
        $repository->update(['is_active' => ! $repository->is_active]);

        Flux::toast(
            variant: 'success',
            text: $repository->is_active ? __('Repository activated.') : __('Repository paused.'),
        );
    }

    public function updateInterval(int $id, int $minutes): void
    {
        validator(['minutes' => $minutes], ['minutes' => ['required', 'integer', 'min:1', 'max:1440']])->validate();

        $repository = $this->findRepository($id);
        $repository->update(['poll_interval_minutes' => $minutes]);

        Flux::toast(variant: 'success', text: __('Polling interval updated.'));
    }

    public function updateProvider(int $id, ?int $providerId): void
    {
        if ($providerId !== null) {
            validator(['providerId' => $providerId], ['providerId' => ['integer', 'exists:ai_providers,id']])->validate();
            AiProvider::query()->where('id', $providerId)->where('user_id', Auth::id())->firstOrFail();
        }

        $repository = $this->findRepository($id);
        $repository->update(['ai_provider_id' => $providerId]);

        Flux::toast(variant: 'success', text: __('AI provider updated.'));
    }

    public function toggleAutoReview(int $id): void
    {
        $repository = $this->findRepository($id);
        $global = $this->globalAutoReview();

        $current = $repository->shouldAutoReviewOnUpdate(
            new AgentSetting(['auto_review' => $global])
        );

        $next = ! $current;

        // Reset to inherited when the new value matches the global default.
        $repository->update(['auto_review_on_update' => $next === $global ? null : $next]);

        Flux::toast(variant: 'success', text: __('Auto-review updated.'));
    }

    #[Computed]
    public function globalAutoReview(): bool
    {
        return (bool) (AgentSetting::query()->where('user_id', Auth::id())->value('auto_review') ?? true);
    }

    public function syncNow(int $id): void
    {
        $repository = $this->findRepository($id);

        if (! $repository->is_active || $repository->paused_until?->isFuture()) {
            Flux::toast(variant: 'warning', text: __('This repository is paused and cannot be polled right now.'));

            return;
        }

        PollRepositoryJob::dispatch($repository->id)->onQueue('polling');

        Flux::toast(variant: 'success', text: __('Poll queued. The status will refresh automatically.'));
    }

    public function resume(int $id): void
    {
        $repository = $this->findRepository($id);
        $repository->update(['paused_until' => null]);

        Flux::toast(variant: 'success', text: __('Repository resumed.'));
    }

    #[Computed]
    public function repositories()
    {
        return Repository::query()
            ->with(['githubConnection', 'aiProvider'])
            ->whereHas('githubConnection', fn ($query) => $query->where('user_id', Auth::id()))
            ->when($this->search !== '', fn ($query) => $query->where('full_name', 'like', '%'.$this->search.'%'))
            ->when($this->connectionFilter, fn ($query) => $query->where('github_connection_id', $this->connectionFilter))
            ->when($this->statusFilter === 'active', fn ($query) => $query->where('is_active', true)->where(fn ($query) => $query->whereNull('paused_until')->orWhere('paused_until', '<=', now())))
            ->when($this->statusFilter === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($this->statusFilter === 'paused', fn ($query) => $query->where('paused_until', '>', now()))
            ->when($this->statusFilter === 'error', fn ($query) => $query->whereNotNull('last_error'))
            ->latest()
            ->paginate(50);
    }

    #[Computed]
    public function connections()
    {
        return GithubConnection::query()->where('user_id', Auth::id())->orderBy('label')->get();
    }

    #[Computed]
    public function providers()
    {
        return AiProvider::query()->where('user_id', Auth::id())->orderBy('name')->get();
    }

    /**
     * Whether any repository for this user can still change on its own.
     * Queries the database across all pages instead of the paginated collection.
     */
    #[Computed]
    public function hasLiveRepositories(): bool
    {
        return Repository::query()
            ->whereHas('githubConnection', fn ($query) => $query->where('user_id', Auth::id()))
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('paused_until')->orWhere('paused_until', '<=', now()))
            ->exists();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->statusFilter !== '' || $this->connectionFilter !== null;
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'statusFilter', 'connectionFilter');
        $this->resetPage();
    }

    private function findRepository(int $id): Repository
    {
        $repository = Repository::query()
            ->whereHas('githubConnection', fn ($query) => $query->where('user_id', Auth::id()))
            ->findOrFail($id);

        $this->authorize('update', $repository->githubConnection);

        return $repository;
    }
}; ?>

<section class="w-full space-y-6">
    <x-ui.page-header
        :title="__('Repositories')"
        :description="__('Monitor polling, errors, and pauses for every repository.')"
    >
        <x-slot:actions>
            @if ($this->connections->where('is_active', true)->isEmpty())
                <flux:button :href="route('github-connections.index')" variant="primary" icon="plus" wire:navigate>
                    {{ __('Connect GitHub') }}
                </flux:button>
            @else
                <flux:select wire:model="connectionId" class="w-full sm:w-56" aria-label="{{ __('GitHub connection') }}">
                    @foreach ($this->connections->where('is_active', true) as $connection)
                        <flux:select.option value="{{ $connection->id }}">{{ $connection->label }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:button
                    wire:click="import"
                    variant="primary"
                    icon="arrow-down-tray"
                    wire:loading.attr="disabled"
                    wire:target="import"
                    class="w-full sm:w-auto"
                >
                    <span wire:loading.remove wire:target="import">{{ __('Import repositories') }}</span>
                    <span wire:loading wire:target="import" class="inline-flex items-center gap-2">
                        <flux:icon name="arrow-path" class="size-4 animate-spin" />
                        {{ __('Importing…') }}
                    </span>
                </flux:button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <flux:input
            wire:model.live.debounce.300ms="search"
            icon="magnifying-glass"
            :placeholder="__('Search repositories…')"
            class="sm:max-w-sm"
        />

        <flux:select wire:model.live="statusFilter" class="sm:w-44" aria-label="{{ __('Status') }}">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="inactive">{{ __('Inactive') }}</flux:select.option>
            <flux:select.option value="paused">{{ __('Paused') }}</flux:select.option>
            <flux:select.option value="error">{{ __('With errors') }}</flux:select.option>
        </flux:select>

        <flux:select wire:model.live="connectionFilter" class="sm:w-52" aria-label="{{ __('Connection') }}">
            <flux:select.option value="">{{ __('All connections') }}</flux:select.option>
            @foreach ($this->connections as $connection)
                <flux:select.option value="{{ $connection->id }}">{{ $connection->label }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($this->hasFilters())
            <flux:button variant="ghost" icon="x-mark" wire:click="clearFilters">
                {{ __('Clear') }}
            </flux:button>
        @endif
    </div>

    <x-ui.section
        :title="__('Your repositories')"
        :description="__('Only this list refreshes automatically; search and filters keep their focus.')"
    >
        <x-slot:actions>
            <flux:button
                size="sm"
                variant="ghost"
                icon="arrow-path"
                wire:click="$refresh"
                :tooltip="__('Refresh now')"
                class="data-loading:opacity-50 data-loading:pointer-events-none"
            >
                {{ __('Refresh') }}
            </flux:button>
        </x-slot:actions>

        <div wire:loading wire:target="import" class="space-y-3">
            <x-ui.skeleton-card :lines="2" />
            <x-ui.skeleton-card :lines="2" />
            <x-ui.skeleton-card :lines="2" />
        </div>

        <div wire:loading.remove wire:target="import">
            @island(name: 'repositories', always: true)
                <div
                    wire:key="repositories-live"
                    @if ($this->hasLiveRepositories) wire:poll.5s.visible @endif
                    class="space-y-3"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        @if ($this->hasLiveRepositories)
                            <span class="inline-flex items-center gap-2 text-sm text-zinc-500 dark:text-zinc-400">
                                <span class="relative flex size-2" aria-hidden="true">
                                    <span class="absolute inline-flex size-full animate-ping rounded-full bg-emerald-400 opacity-75"></span>
                                    <span class="relative inline-flex size-2 rounded-full bg-emerald-500"></span>
                                </span>

                                {{ __('Live · every 5 s') }}
                            </span>
                        @else
                            <span class="inline-flex items-center gap-2 text-sm text-zinc-500 dark:text-zinc-400">
                                <span class="size-2 rounded-full bg-zinc-300 dark:bg-zinc-600" aria-hidden="true"></span>

                                {{ __('Idle · updates paused') }}
                            </span>
                        @endif

                        <flux:text size="sm" variant="subtle">
                            {{ trans_choice(':count repository|:count repositories', $this->repositories->total(), ['count' => $this->repositories->total()]) }}
                        </flux:text>
                    </div>

                    @forelse ($this->repositories as $repository)
                        <flux:card wire:key="repository-{{ $repository->id }}">
                            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0 space-y-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <flux:heading size="lg" class="min-w-0 truncate">
                                            {{ $repository->full_name }}
                                        </flux:heading>

                                        @php
                                            $repositoryStatus = $repository->paused_until?->isFuture()
                                                ? 'paused'
                                                : ($repository->is_active ? 'active' : 'inactive');
                                        @endphp

                                        <x-ui.status-badge :status="$repositoryStatus" />

                                        @if ($repository->last_error)
                                            <x-ui.status-badge status="failed" :label="__('Error')" :dot="false" />
                                        @endif
                                    </div>

                                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-zinc-500 dark:text-zinc-400">
                                        <span class="inline-flex items-center gap-1.5">
                                            <flux:icon name="arrow-path" class="size-4" />
                                            {{ __('Last poll:') }}
                                            <x-format.time-ago :value="$repository->last_polled_at" />
                                        </span>

                                        @if ($repository->paused_until?->isFuture())
                                            <span class="inline-flex items-center gap-1.5 text-amber-600 dark:text-amber-400">
                                                <flux:icon name="pause" class="size-4" />
                                                {{ __('Paused until') }}
                                                <x-format.time-ago :value="$repository->paused_until" />
                                            </span>
                                        @endif

                                        <span class="inline-flex items-center gap-1.5">
                                            <flux:icon name="clock" class="size-4" />
                                            {{ trans_choice(':count min|:count min', $repository->poll_interval_minutes, ['count' => $repository->poll_interval_minutes]) }}
                                        </span>

                                        <span class="inline-flex items-center gap-1.5">
                                            <flux:icon name="signal" class="size-4" />
                                            {{ $repository->githubConnection?->label }}
                                        </span>

                                        <span class="inline-flex items-center gap-1.5">
                                            <flux:icon name="cpu-chip" class="size-4" />
                                            {{ $repository->aiProvider?->name ?? __('Default AI provider') }}
                                        </span>
                                    </div>

                                    @if ($repository->last_error)
                                        <div class="flex items-start gap-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-400/10 dark:text-red-400">
                                            <flux:icon name="exclamation-triangle" class="mt-0.5 size-4 shrink-0" />
                                            <span class="min-w-0 break-words">{{ \Illuminate\Support\Str::limit($repository->last_error, 180) }}</span>
                                        </div>
                                    @endif
                                </div>

                                <div class="flex shrink-0 flex-wrap items-center gap-2">
                                    <flux:tooltip :content="$repository->is_active ? __('Pause polling') : __('Activate polling')">
                                        <flux:switch
                                            wire:click="toggle({{ $repository->id }})"
                                            :checked="$repository->is_active"
                                            aria-label="{{ __('Active') }}"
                                            class="data-loading:opacity-50 data-loading:pointer-events-none"
                                        />
                                    </flux:tooltip>

                                    @if ($repository->paused_until?->isFuture())
                                        <flux:button
                                            size="sm"
                                            variant="filled"
                                            icon="play"
                                            wire:click="resume({{ $repository->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="resume"
                                            class="data-loading:opacity-50 data-loading:pointer-events-none"
                                        >
                                            {{ __('Resume') }}
                                        </flux:button>
                                    @else
                                        <flux:button
                                            size="sm"
                                            variant="filled"
                                            icon="arrow-path"
                                            wire:click="syncNow({{ $repository->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="syncNow"
                                            :disabled="! $repository->is_active"
                                            class="data-loading:opacity-50 data-loading:pointer-events-none"
                                        >
                                            {{ __('Sync now') }}
                                        </flux:button>
                                    @endif
                                </div>
                            </div>

                            <div class="mt-4 flex flex-col gap-3 border-t border-zinc-200 pt-4 sm:flex-row sm:items-center dark:border-zinc-700">
                                <flux:dropdown>
                                    <flux:button size="sm" variant="ghost" icon="clock" icon:trailing="chevron-down">
                                        {{ trans_choice(':count min|:count min', $repository->poll_interval_minutes, ['count' => $repository->poll_interval_minutes]) }}
                                    </flux:button>

                                    <flux:menu>
                                        <flux:menu.radio.group>
                                            @foreach ([1, 5, 10, 15, 30, 60] as $minutes)
                                                <flux:menu.radio
                                                    wire:click="updateInterval({{ $repository->id }}, {{ $minutes }})"
                                                    :checked="$repository->poll_interval_minutes === $minutes"
                                                >
                                                    {{ trans_choice(':count minute|:count minutes', $minutes, ['count' => $minutes]) }}
                                                </flux:menu.radio>
                                            @endforeach
                                        </flux:menu.radio.group>
                                    </flux:menu>
                                </flux:dropdown>

                                <div class="flex items-center gap-2">
                                    <flux:switch
                                        wire:click="toggleAutoReview({{ $repository->id }})"
                                        :checked="$repository->shouldAutoReviewOnUpdate(new \App\Models\AgentSetting(['auto_review' => $this->globalAutoReview()]))"
                                        aria-label="{{ __('Auto-review on update') }}"
                                        class="data-loading:opacity-50 data-loading:pointer-events-none"
                                    />
                                    @if ($repository->auto_review_on_update === null)
                                        <flux:badge size="sm" color="zinc">{{ __('Inherited') }}</flux:badge>
                                    @else
                                        <flux:badge size="sm" color="blue">{{ __('Override') }}</flux:badge>
                                    @endif
                                </div>

                                <flux:dropdown>
                                    <flux:button size="sm" variant="ghost" icon="cpu-chip" icon:trailing="chevron-down">
                                        {{ $repository->aiProvider?->name ?? __('Default provider') }}
                                    </flux:button>

                                    <flux:menu>
                                        <flux:menu.radio.group>
                                            <flux:menu.radio
                                                wire:click="updateProvider({{ $repository->id }}, null)"
                                                :checked="$repository->ai_provider_id === null"
                                            >
                                                {{ __('Default provider') }}
                                            </flux:menu.radio>

                                            @foreach ($this->providers as $provider)
                                                <flux:menu.radio
                                                    wire:click="updateProvider({{ $repository->id }}, {{ $provider->id }})"
                                                    :checked="$repository->ai_provider_id === $provider->id"
                                                >
                                                    {{ $provider->name }}
                                                </flux:menu.radio>
                                            @endforeach
                                        </flux:menu.radio.group>
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </flux:card>
                    @empty
                        @if ($this->hasFilters())
                            <x-ui.empty-state
                                icon="magnifying-glass"
                                :title="__('No repositories match your filters')"
                                :description="__('Try a different search, status, or connection, or clear the filters above.')"
                            />
                        @else
                            <x-ui.empty-state
                                icon="folder-git-2"
                                :title="__('No repositories yet')"
                                :description="__('Import repositories from a GitHub connection to start polling for pull requests.')"
                            >
                                @if ($this->connections->where('is_active', true)->isNotEmpty())
                                    <flux:button
                                        size="sm"
                                        variant="primary"
                                        icon="arrow-down-tray"
                                        wire:click="import"
                                        wire:loading.attr="disabled"
                                        wire:target="import"
                                    >
                                        {{ __('Import repositories') }}
                                    </flux:button>
                                @else
                                    <flux:button
                                        size="sm"
                                        variant="primary"
                                        icon="plus"
                                        :href="route('github-connections.index')"
                                        wire:navigate
                                    >
                                        {{ __('Connect GitHub') }}
                                    </flux:button>
                                @endif
                            </x-ui.empty-state>
                        @endif
                    @endforelse
                </div>
            @endisland

            <div class="pt-2">
                {{ $this->repositories->links() }}
            </div>
        </div>
    </x-ui.section>
</section>
