<?php

use App\Models\AiProvider;
use App\Services\AI\AiProviderService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('AI Providers')] class extends Component {
    public ?int $editingId = null;
    public string $name = '';
    public string $type = 'openai_compatible';
    public string $base_url = '';
    public string $api_key = '';
    public string $model = '';
    public string $extra_headers = '';
    public int $priority = 0;
    public bool $is_active = true;
    public string $testResult = '';

    public function resetForm(): void
    {
        $this->editingId = null;
        $this->name = '';
        $this->type = 'openai_compatible';
        $this->base_url = '';
        $this->api_key = '';
        $this->model = '';
        $this->extra_headers = '';
        $this->priority = 0;
        $this->is_active = true;
        $this->testResult = '';
    }

    public function edit(int $id): void
    {
        $p = AiProvider::where('user_id', Auth::id())->findOrFail($id);
        $this->editingId = $p->id;
        $this->name = $p->name;
        $this->type = $p->type;
        $this->base_url = $p->base_url;
        $this->api_key = '';
        $this->model = $p->model ?? '';
        $this->extra_headers = $p->extra_headers ? json_encode($p->extra_headers) : '';
        $this->priority = $p->priority;
        $this->is_active = $p->is_active;
    }

    public function save(): void
    {
        $validated = $this->validate([
            'name' => 'required|string|max:255',
            'type' => 'required|in:openai_compatible,anthropic_compatible',
            'base_url' => 'required|url',
            'api_key' => $this->editingId ? 'nullable|string' : 'required|string',
            'model' => 'nullable|string|max:255',
            'extra_headers' => 'nullable|json',
            'priority' => 'integer|min:0',
            'is_active' => 'boolean',
        ]);

        $data = [
            'user_id' => Auth::id(),
            'name' => $validated['name'],
            'type' => $validated['type'],
            'base_url' => $validated['base_url'],
            'model' => $validated['model'] ?? null,
            'extra_headers' => $validated['extra_headers'] ? json_decode($validated['extra_headers'], true) : null,
            'priority' => $validated['priority'],
            'is_active' => $validated['is_active'],
        ];

        if (! empty($this->api_key)) {
            $data['api_key'] = $this->api_key;
        }

        if ($this->editingId) {
            $provider = AiProvider::where('user_id', Auth::id())->findOrFail($this->editingId);
            $this->authorize('update', $provider);
            $provider->update($data);
        } else {
            $this->authorize('create', AiProvider::class);
            AiProvider::create($data);
        }

        Flux::toast(variant: 'success', text: __('Saved.'));
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        $provider = AiProvider::where('user_id', Auth::id())->findOrFail($id);
        $this->authorize('delete', $provider);
        $provider->delete();
        Flux::toast(variant: 'success', text: __('Deleted.'));
    }

    public function test(int $id): void
    {
        $p = AiProvider::where('user_id', Auth::id())->findOrFail($id);
        $this->authorize('view', $p);
        $result = app(AiProviderService::class)->testConnection($p);
        $this->testResult = $result['message'];
        if ($result['ok']) {
            Flux::toast(variant: 'success', text: $result['message']);
        } else {
            Flux::toast(variant: 'danger', text: $result['message']);
        }
    }

    #[\Livewire\Attributes\Computed]
    public function providers()
    {
        return app(AiProviderService::class)->orderedForUser(Auth::id());
    }
}; ?>

<section class="w-full space-y-6">
    <flux:heading level="2">{{ __('AI Providers') }}</flux:heading>

    <form wire:submit="save" class="space-y-4">
        <flux:input wire:model="name" :label="__('Name')" />
        <flux:select wire:model="type" :label="__('Type')">
            <option value="openai_compatible">OpenAI compatible</option>
            <option value="anthropic_compatible">Anthropic compatible</option>
        </flux:select>
        <flux:input wire:model="base_url" :label="__('Base URL')" />
        <flux:input wire:model="api_key" type="password" :label="__('API Key')" placeholder="••••" />
        <flux:input wire:model="model" :label="__('Model')" />
        <flux:textarea wire:model="extra_headers" :label="__('Extra Headers (JSON)')" />
        <flux:input wire:model="priority" type="number" :label="__('Priority')" />
        <flux:checkbox wire:model="is_active" :label="__('Active')" />
        <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
        <flux:button type="button" wire:click="resetForm">{{ __('Cancel') }}</flux:button>
    </form>

    <div class="space-y-2">
        @foreach ($this->providers as $p)
            <div class="flex items-center justify-between border p-3 rounded">
                <div>
                    <div class="font-medium">{{ $p->name }} ({{ $p->type }})</div>
                    <div class="text-sm text-gray-500">{{ $p->base_url }} — {{ $p->model }} — priority {{ $p->priority }}</div>
                    <div class="text-sm">API key: ••••</div>
                </div>
                <div class="flex gap-2">
                    <flux:button size="sm" wire:click="test({{ $p->id }})">{{ __('Test') }}</flux:button>
                    <flux:button size="sm" wire:click="edit({{ $p->id }})">{{ __('Edit') }}</flux:button>
                    <flux:button size="sm" variant="danger" wire:click="delete({{ $p->id }})">{{ __('Delete') }}</flux:button>
                </div>
            </div>
        @endforeach
    </div>
    @if ($testResult)
        <div class="text-sm">{{ $testResult }}</div>
    @endif
</section>
