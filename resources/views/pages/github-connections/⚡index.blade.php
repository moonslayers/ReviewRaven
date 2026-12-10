<?php

use App\Models\GithubConnection;
use App\Services\GitHub\GithubConnectionService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('GitHub connections')] class extends Component {
    public string $label = '';
    public string $token = '';
    public ?int $editingId = null;
    public bool $showToken = false;

    public function save(GithubConnectionService $service): void
    {
        $this->validate([
            'label' => ['required', 'string', 'max:255'],
            'token' => ['required', 'string', 'min:10'],
        ]);

        $this->authorize('create', GithubConnection::class);

        $info = $service->validateToken($this->token);

        GithubConnection::create([
            'user_id' => Auth::id(),
            'label' => $this->label,
            'token' => $this->token,
            'github_login' => $info['login'],
            'scopes' => $info['scopes'],
            'is_active' => true,
        ]);

        $this->reset(['label', 'token']);
        Flux::toast(variant: 'success', text: __('Connection saved.'));
    }

    public function delete(int $id): void
    {
        $conn = GithubConnection::findOrFail($id);
        $this->authorize('delete', $conn);
        $conn->delete();
        Flux::toast(variant: 'success', text: __('Deleted.'));
    }

    public function replaceToken(int $id, GithubConnectionService $service): void
    {
        $this->validate(['token' => ['required', 'string', 'min:10']]);
        $conn = GithubConnection::findOrFail($id);
        $this->authorize('update', $conn);
        $info = $service->validateToken($this->token);
        $conn->update([
            'token' => $this->token,
            'github_login' => $info['login'],
            'scopes' => $info['scopes'],
        ]);
        $this->reset('token');
        Flux::toast(variant: 'success', text: __('Token replaced.'));
    }

    public function connections()
    {
        return GithubConnection::query()->where('user_id', Auth::id())->latest()->get();
    }
}; ?>

<section class="w-full space-y-6">
    <flux:heading level="2">{{ __('GitHub connections') }}</flux:heading>

    <form wire:submit="save" class="space-y-4 max-w-xl">
        <flux:input wire:model="label" :label="__('Label')" required />
        <flux:input wire:model="token" :label="__('Token')" type="password" required />
        <flux:button type="submit" variant="primary">{{ __('Validate & save') }}</flux:button>
    </form>

    <div class="space-y-3">
        @foreach ($this->connections() as $c)
            <div class="rounded-lg border p-4 dark:border-zinc-700">
                <div class="flex items-center justify-between">
                    <div>
                        <div class="font-medium">{{ $c->label }} — {{ $c->github_login }}</div>
                        <div class="text-sm text-zinc-500">{{ implode(', ', $c->scopes ?? []) }}</div>
                        <div class="text-sm text-zinc-400">••••••••</div>
                    </div>
                    <flux:button wire:click="delete({{ $c->id }})" variant="danger" size="sm">{{ __('Delete') }}</flux:button>
                </div>
                <div class="mt-3 flex gap-2">
                    <flux:input wire:model="token" type="password" placeholder="{{ __('New token') }}" />
                    <flux:button wire:click="replaceToken({{ $c->id }})" size="sm">{{ __('Replace') }}</flux:button>
                </div>
            </div>
        @endforeach
    </div>
</section>