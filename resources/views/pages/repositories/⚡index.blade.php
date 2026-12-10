<?php

use App\Models\GithubConnection;
use App\Models\Repository;
use App\Services\GitHub\GithubConnectionService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Repositories')] class extends Component {
    use WithPagination;

    public ?int $connectionId = null;

    public string $search = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function import(GithubConnectionService $service): void
    {
        $this->validate(['connectionId' => ['required', 'integer', 'exists:github_connections,id']]);
        $conn = GithubConnection::where('id', $this->connectionId)->where('user_id', Auth::id())->firstOrFail();
        $n = $service->importRepositories($conn);
        Flux::toast(variant: 'success', text: __('Imported :n repositories.', ['n' => $n]));
    }

    public function toggle(int $id): void
    {
        $repo = Repository::whereHas('githubConnection', fn ($q) => $q->where('user_id', Auth::id()))->findOrFail($id);
        $this->authorize('update', $repo->githubConnection);
        $repo->update(['is_active' => ! $repo->is_active]);
    }

    public function updateInterval(int $id, int $minutes): void
    {
        validator(['minutes' => $minutes], ['minutes' => ['required', 'integer', 'min:1', 'max:1440']])->validate();
        $repo = Repository::whereHas('githubConnection', fn ($q) => $q->where('user_id', Auth::id()))->findOrFail($id);
        $this->authorize('update', $repo->githubConnection);
        $repo->update(['poll_interval_minutes' => $minutes]);
    }

    public function updateProvider(int $id, ?int $providerId): void
    {
        if ($providerId !== null) {
            validator(['providerId' => $providerId], ['providerId' => ['integer', 'exists:ai_providers,id']])->validate();
            \App\Models\AiProvider::where('id', $providerId)->where('user_id', Auth::id())->firstOrFail();
        }
        $repo = Repository::whereHas('githubConnection', fn ($q) => $q->where('user_id', Auth::id()))->findOrFail($id);
        $this->authorize('update', $repo->githubConnection);
        $repo->update(['ai_provider_id' => $providerId]);
    }

    public function repositories()
    {
        return Repository::with(['githubConnection', 'aiProvider'])
            ->whereHas('githubConnection', fn ($q) => $q->where('user_id', Auth::id()))
            ->when($this->search !== '', fn ($q) => $q->where('full_name', 'like', '%'.$this->search.'%'))
            ->latest()
            ->paginate(50);
    }

    public function connections()
    {
        return GithubConnection::query()->where('user_id', Auth::id())->where('is_active', true)->get();
    }

    public function providers()
    {
        return \App\Models\AiProvider::query()->where('user_id', Auth::id())->get();
    }
}; ?>

<section class="w-full space-y-6">
    <flux:heading level="2">{{ __('Repositories') }}</flux:heading>

    <div class="flex gap-2 items-end">
        <flux:select wire:model="connectionId" :label="__('Connection')">
            <flux:select.option value="">{{ __('Select') }}</flux:select.option>
            @foreach ($this->connections() as $c)
                <flux:select.option value="{{ $c->id }}">{{ $c->label }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:button wire:click="import" variant="primary">{{ __('Import repos') }}</flux:button>
    </div>

    <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search repositories...')" />

    <div class="space-y-3">
        @php($repositories = $this->repositories())
        @foreach ($repositories as $r)
            <div class="rounded-lg border p-4 dark:border-zinc-700">
                <div class="flex items-center justify-between">
                    <div class="font-medium">{{ $r->full_name }}</div>
                    <flux:switch wire:click="toggle({{ $r->id }})" :checked="$r->is_active" />
                </div>
                <div class="mt-2 grid grid-cols-1 md:grid-cols-3 gap-2">
                    <flux:input type="number" value="{{ $r->poll_interval_minutes }}" wire:change="updateInterval({{ $r->id }}, $event.target.value)" :label="__('Poll interval (min)')" />
                    <flux:select wire:change="updateProvider({{ $r->id }}, $event.target.value)" :label="__('AI provider override')">
                        <flux:select.option value="">{{ __('Default') }}</flux:select.option>
                        @foreach ($this->providers() as $p)
                            <flux:select.option value="{{ $p->id }}" :selected="$r->ai_provider_id === $p->id">{{ $p->name ?? $p->id }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <div class="text-sm text-zinc-500">
                        @if ($r->last_polled_at) {{ __('Last polled:') }} {{ $r->last_polled_at }} @endif
                        @if ($r->last_error) <div class="text-red-500">{{ $r->last_error }}</div> @endif
                        @if ($r->paused_until) <div>{{ __('Paused until:') }} {{ $r->paused_until }}</div> @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    {{ $repositories->links() }}
</section>