<?php

use App\Models\GithubConnection;
use App\Services\GitHub\GithubConnectionService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('GitHub connections')] class extends Component
{
    public string $label = '';

    public string $token = '';

    public string $search = '';

    public ?int $replacingId = null;

    public string $replacementToken = '';

    public ?int $deletingId = null;

    public function save(GithubConnectionService $service): void
    {
        $this->validate([
            'label' => ['required', 'string', 'max:255'],
            'token' => ['required', 'string', 'min:10'],
        ]);

        $this->authorize('create', GithubConnection::class);

        try {
            $info = $service->validateToken($this->token);
        } catch (\Throwable $exception) {
            report($exception);
            $this->addError('token', __('GitHub rejected this token. Check that it is valid and has repo scope.'));

            return;
        }

        GithubConnection::create([
            'user_id' => Auth::id(),
            'label' => $this->label,
            'token' => $this->token,
            'github_login' => $info['login'],
            'scopes' => $info['scopes'],
            'is_active' => true,
        ]);

        $this->reset('label', 'token');
        $this->resetValidation();

        Flux::toast(variant: 'success', text: __('Connection saved.'));
    }

    public function toggleActive(int $id): void
    {
        $connection = $this->findConnection($id);
        $connection->update(['is_active' => ! $connection->is_active]);

        Flux::toast(
            variant: 'success',
            text: $connection->is_active ? __('Connection activated.') : __('Connection deactivated.'),
        );
    }

    public function syncRepositories(int $id, GithubConnectionService $service): void
    {
        $connection = $this->findConnection($id);

        try {
            $imported = $service->importRepositories($connection);
        } catch (\Throwable $exception) {
            report($exception);

            Flux::toast(variant: 'danger', text: __('Could not sync repositories. Check that the token is still valid.'));

            return;
        }

        Flux::toast(
            variant: 'success',
            text: trans_choice('Imported :count repository.|Imported :count repositories.', $imported, ['count' => $imported]),
        );
    }

    public function openReplace(int $id): void
    {
        $this->findConnection($id);

        $this->replacingId = $id;
        $this->replacementToken = '';
        $this->resetValidation('replacementToken');

        Flux::modal('replace-token')->show();
    }

    public function replaceToken(GithubConnectionService $service): void
    {
        $this->validate([
            'replacementToken' => ['required', 'string', 'min:10'],
        ]);

        if ($this->replacingId === null) {
            return;
        }

        $connection = $this->findConnection($this->replacingId);

        try {
            $info = $service->validateToken($this->replacementToken);
        } catch (\Throwable $exception) {
            report($exception);
            $this->addError('replacementToken', __('GitHub rejected this token. Check that it is valid and has repo scope.'));

            return;
        }

        $connection->update([
            'token' => $this->replacementToken,
            'github_login' => $info['login'],
            'scopes' => $info['scopes'],
        ]);

        Flux::modal('replace-token')->close();
        $this->reset('replacementToken', 'replacingId');

        Flux::toast(variant: 'success', text: __('Token replaced.'));
    }

    public function openDelete(int $id): void
    {
        $connection = GithubConnection::query()->where('user_id', Auth::id())->findOrFail($id);
        $this->authorize('delete', $connection);

        $this->deletingId = $id;

        Flux::modal('delete-connection')->show();
    }

    public function confirmDelete(): void
    {
        if ($this->deletingId === null) {
            return;
        }

        $connection = GithubConnection::query()->where('user_id', Auth::id())->findOrFail($this->deletingId);
        $this->authorize('delete', $connection);

        $connection->delete();

        Flux::modal('delete-connection')->close();
        $this->reset('deletingId');

        Flux::toast(variant: 'success', text: __('Connection deleted.'));
    }

    #[Computed]
    public function connections()
    {
        return GithubConnection::query()
            ->where('user_id', Auth::id())
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('label', 'like', '%'.$this->search.'%')
                ->orWhere('github_login', 'like', '%'.$this->search.'%')))
            ->withCount('repositories')
            ->withCount([
                'repositories as active_repositories_count' => fn ($query) => $query->where('is_active', true),
                'repositories as errored_repositories_count' => fn ($query) => $query->whereNotNull('last_error'),
                'repositories as paused_repositories_count' => fn ($query) => $query->where('paused_until', '>', now()),
            ])
            ->withMax('repositories', 'last_polled_at')
            ->latest()
            ->get();
    }

    /**
     * Whether any of this user's connections has a repository that can still
     * change on its own. Queries the database instead of the rendered collection.
     */
    #[Computed]
    public function hasLiveConnections(): bool
    {
        return GithubConnection::query()
            ->where('user_id', Auth::id())
            ->whereHas('repositories', fn ($query) => $query->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('paused_until')->orWhere('paused_until', '<=', now())))
            ->exists();
    }

    private function findConnection(int $id): GithubConnection
    {
        $connection = GithubConnection::query()->where('user_id', Auth::id())->findOrFail($id);
        $this->authorize('update', $connection);

        return $connection;
    }
}; ?>

<section class="w-full space-y-6">
    <x-ui.page-header
        :title="__('GitHub connections')"
        :description="__('Connect GitHub accounts, rotate tokens, and keep repositories in sync.')"
    >
        <x-slot:actions>
            <flux:button :href="route('repositories.index')" icon="folder-git-2" wire:navigate>
                {{ __('View repositories') }}
            </flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.section
        :title="__('Connect a GitHub account')"
        :description="__('Tokens are encrypted at rest and only used to poll your repositories.')"
    >
        <flux:card>
            <form wire:submit="save" class="space-y-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Label') }}</flux:label>
                        <flux:input wire:model="label" placeholder="{{ __('Personal') }}" />
                        <flux:error name="label" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Personal access token') }}</flux:label>
                        <flux:input wire:model="token" type="password" viewable />
                        <flux:error name="token" />
                    </flux:field>
                </div>

                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <flux:text size="sm" variant="subtle">
                        {{ __('The token needs the repo scope to read pull requests.') }}
                    </flux:text>

                    <flux:button
                        type="submit"
                        variant="primary"
                        icon="plus"
                        wire:loading.attr="disabled"
                        wire:target="save"
                        class="w-full sm:w-auto"
                    >
                        <span wire:loading.remove wire:target="save">{{ __('Connect') }}</span>
                        <span wire:loading wire:target="save" class="inline-flex items-center gap-2">
                            <flux:icon name="arrow-path" class="size-4 animate-spin" />
                            {{ __('Validating…') }}
                        </span>
                    </flux:button>
                </div>
            </form>
        </flux:card>
    </x-ui.section>

    <x-ui.section
        :title="__('Connections')"
        :description="__('Status, repository counts, and errors refresh automatically.')"
    >
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="magnifying-glass"
                :placeholder="__('Search by label or GitHub login…')"
                class="sm:max-w-sm"
            />

            @if ($search !== '')
                <flux:button variant="ghost" icon="x-mark" wire:click="$set('search', '')">
                    {{ __('Clear') }}
                </flux:button>
            @endif
        </div>

        @island(name: 'connections', always: true)
            <div
                wire:key="connections-live"
                @if ($this->hasLiveConnections) wire:poll.5s.visible @endif
                class="space-y-3"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    @if ($this->hasLiveConnections)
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
                        {{ trans_choice(':count connection|:count connections', $this->connections->count(), ['count' => $this->connections->count()]) }}
                    </flux:text>
                </div>

                @forelse ($this->connections as $connection)
                    <flux:card wire:key="connection-{{ $connection->id }}">
                        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                            <div class="min-w-0 space-y-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:heading size="lg" class="min-w-0 truncate">
                                        {{ $connection->label }}
                                    </flux:heading>

                                    <x-ui.status-badge :status="$connection->is_active ? 'active' : 'inactive'" />

                                    @if ($connection->errored_repositories_count > 0)
                                        <x-ui.status-badge
                                            status="failed"
                                            :label="trans_choice(':count error|:count errors', $connection->errored_repositories_count, ['count' => $connection->errored_repositories_count])"
                                            :dot="false"
                                        />
                                    @endif

                                    @if ($connection->paused_repositories_count > 0)
                                        <x-ui.status-badge
                                            status="paused"
                                            :label="trans_choice(':count paused|:count paused', $connection->paused_repositories_count, ['count' => $connection->paused_repositories_count])"
                                            :dot="false"
                                        />
                                    @endif
                                </div>

                                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-zinc-500 dark:text-zinc-400">
                                    <span class="inline-flex items-center gap-1.5">
                                        <flux:icon name="user-circle" class="size-4" />
                                        {{ $connection->github_login ?? __('Unknown account') }}
                                    </span>

                                    <span class="inline-flex items-center gap-1.5">
                                        <flux:icon name="folder-git-2" class="size-4" />
                                        {{ trans_choice(':count repository|:count repositories', $connection->repositories_count, ['count' => $connection->repositories_count]) }}
                                    </span>

                                    @if ($connection->active_repositories_count > 0)
                                        <span class="inline-flex items-center gap-1.5 text-emerald-600 dark:text-emerald-400">
                                            <flux:icon name="signal" class="size-4" />
                                            {{ trans_choice(':count active|:count active', $connection->active_repositories_count, ['count' => $connection->active_repositories_count]) }}
                                        </span>
                                    @endif

                                    <span class="inline-flex items-center gap-1.5">
                                        <flux:icon name="arrow-path" class="size-4" />
                                        {{ __('Last activity:') }}
                                        <x-format.time-ago :value="$connection->repositories_max_last_polled_at" />
                                    </span>
                                </div>

                                @if (! empty($connection->scopes))
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @foreach (array_slice($connection->scopes, 0, 4) as $scope)
                                            <flux:badge size="sm" color="zinc">{{ $scope }}</flux:badge>
                                        @endforeach

                                        @if (count($connection->scopes) > 4)
                                            <flux:badge size="sm" color="zinc">+{{ count($connection->scopes) - 4 }}</flux:badge>
                                        @endif
                                    </div>
                                @endif
                            </div>

                            <div class="flex shrink-0 flex-wrap items-center gap-2">
                                <flux:tooltip :content="$connection->is_active ? __('Deactivate') : __('Activate')">
                                    <flux:switch
                                        wire:click="toggleActive({{ $connection->id }})"
                                        :checked="$connection->is_active"
                                        aria-label="{{ __('Active') }}"
                                        class="data-loading:opacity-50 data-loading:pointer-events-none"
                                    />
                                </flux:tooltip>

                                <flux:tooltip :content="__('Sync repositories')">
                                    <flux:button
                                        size="sm"
                                        icon="arrow-path"
                                        wire:click="syncRepositories({{ $connection->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="syncRepositories"
                                        aria-label="{{ __('Sync repositories') }}"
                                        class="data-loading:opacity-50 data-loading:pointer-events-none"
                                    />
                                </flux:tooltip>

                                <flux:tooltip :content="__('Replace token')">
                                    <flux:button size="sm" icon="key" wire:click="openReplace({{ $connection->id }})" aria-label="{{ __('Replace token') }}" />
                                </flux:tooltip>

                                <flux:tooltip :content="__('Delete connection')">
                                    <flux:button size="sm" variant="danger" icon="trash" wire:click="openDelete({{ $connection->id }})" aria-label="{{ __('Delete connection') }}" />
                                </flux:tooltip>
                            </div>
                        </div>
                    </flux:card>
                @empty
                    @if ($search !== '')
                        <x-ui.empty-state
                            icon="magnifying-glass"
                            :title="__('No connections match your search')"
                            :description="__('Try a different label or GitHub login, or clear the search above.')"
                        />
                    @else
                        <x-ui.empty-state
                            icon="link"
                            :title="__('No GitHub connections yet')"
                            :description="__('Add a personal access token above to start importing repositories.')"
                        />
                    @endif
                @endforelse
            </div>
        @endisland
    </x-ui.section>

    <flux:modal name="replace-token" class="md:w-96">
        <form wire:submit="replaceToken" class="space-y-4">
            <div>
                <flux:heading size="lg">{{ __('Replace token') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Paste a new personal access token for this connection.') }}</flux:text>
            </div>

            <flux:field>
                <flux:label>{{ __('New token') }}</flux:label>
                <flux:input wire:model="replacementToken" type="password" viewable />
                <flux:error name="replacementToken" />
            </flux:field>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="replaceToken">
                    <span wire:loading.remove wire:target="replaceToken">{{ __('Replace token') }}</span>
                    <span wire:loading wire:target="replaceToken" class="inline-flex items-center gap-2">
                        <flux:icon name="arrow-path" class="size-4 animate-spin" />
                        {{ __('Validating…') }}
                    </span>
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="delete-connection" class="md:w-96">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">{{ __('Delete connection?') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Its repositories, pull requests, and review history will also be deleted. This cannot be undone.') }}
                </flux:text>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" wire:click="confirmDelete" wire:loading.attr="disabled" wire:target="confirmDelete">
                    <span wire:loading.remove wire:target="confirmDelete">{{ __('Delete connection') }}</span>
                    <span wire:loading wire:target="confirmDelete" class="inline-flex items-center gap-2">
                        <flux:icon name="arrow-path" class="size-4 animate-spin" />
                        {{ __('Deleting…') }}
                    </span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</section>
