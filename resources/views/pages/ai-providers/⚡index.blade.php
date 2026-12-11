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
        $this->type = $p->type instanceof \BackedEnum ? $p->type->value : (string) $p->type;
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

<section class="w-full space-y-8">
    <x-ui.page-header
        :title="__('AI Providers')"
        :description="__('Configure the models and endpoints that run your reviews. Providers are used in priority order.')"
    />

    <div class="grid gap-6 lg:grid-cols-5">
        <flux:card class="h-fit space-y-6 lg:col-span-2">
            <x-ui.section
                :title="$editingId ? __('Edit provider') : __('Add provider')"
                :description="__('Keys are stored securely and are never shown again.')"
            >
                <form wire:submit="save" class="space-y-4">
                    <flux:input wire:model="name" :label="__('Name')" placeholder="OpenAI" autocomplete="off" />
                    <flux:select wire:model="type" :label="__('Type')">
                        <flux:select.option value="openai_compatible">OpenAI compatible</flux:select.option>
                        <flux:select.option value="anthropic_compatible">Anthropic compatible</flux:select.option>
                    </flux:select>
                    <flux:input wire:model="base_url" :label="__('Base URL')" placeholder="https://api.openai.com/v1" />
                    <flux:input wire:model="api_key" type="password" :label="__('API Key')" placeholder="••••" viewable />
                    <flux:input wire:model="model" :label="__('Model')" placeholder="gpt-4o-mini" />
                    <div class="grid items-end gap-4 sm:grid-cols-2">
                        <flux:input wire:model="priority" type="number" min="0" :label="__('Priority')" />
                        <div class="pb-2">
                            <flux:switch wire:model="is_active" :label="__('Active')" align="left" />
                        </div>
                    </div>
                    <flux:textarea wire:model="extra_headers" :label="__('Extra headers (JSON)')" rows="3" placeholder='{"X-Custom-Header": "value"}' />
                    <div class="flex flex-wrap items-center gap-2 pt-2">
                        <flux:button type="submit" variant="primary" icon="check">{{ __('Save') }}</flux:button>
                        <flux:button type="button" variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</flux:button>
                    </div>
                </form>
            </x-ui.section>
        </flux:card>

        <div class="space-y-4 lg:col-span-3">
            <x-ui.section
                :title="__('Configured providers')"
                :description="__('Test a provider to verify its connection before a review runs.')"
            >
                <div class="space-y-3">
                    @forelse ($this->providers as $p)
                        <flux:card wire:key="provider-{{ $p->id }}" class="space-y-3">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0 space-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <flux:heading size="lg" class="truncate">{{ $p->name }}</flux:heading>
                                        <x-ui.status-badge :status="$p->is_active ? 'active' : 'inactive'" />
                                    </div>
                                    <flux:text size="sm" class="truncate">{{ $p->base_url }}</flux:text>
                                </div>
                                <flux:badge color="zinc" size="sm">{{ $p->type instanceof \BackedEnum ? $p->type->value : $p->type }}</flux:badge>
                            </div>

                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-zinc-500 dark:text-zinc-400">
                                @if ($p->model)
                                    <span class="truncate">{{ $p->model }}</span>
                                @endif
                                <span>{{ __('Priority') }}: {{ $p->priority }}</span>
                                <span>{{ __('API key') }}: ••••</span>
                            </div>

                            <div class="flex flex-wrap gap-2">
                                <flux:button size="sm" icon="bolt" wire:click="test({{ $p->id }})">{{ __('Test') }}</flux:button>
                                <flux:button size="sm" icon="pencil-square" wire:click="edit({{ $p->id }})">{{ __('Edit') }}</flux:button>
                                <flux:button size="sm" variant="danger" icon="trash" wire:click="delete({{ $p->id }})">{{ __('Delete') }}</flux:button>
                            </div>
                        </flux:card>
                    @empty
                        <x-ui.empty-state
                            icon="cpu-chip"
                            :title="__('No providers yet')"
                            :description="__('Add your first provider to start reviewing pull requests.')"
                        />
                    @endforelse
                </div>
            </x-ui.section>

            @if ($testResult)
                <flux:callout icon="signal">
                    <flux:callout.heading>{{ __('Connection test') }}</flux:callout.heading>
                    <flux:callout.text>{{ $testResult }}</flux:callout.text>
                </flux:callout>
            @endif
        </div>
    </div>
</section>
