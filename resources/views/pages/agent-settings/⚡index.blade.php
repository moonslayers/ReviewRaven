<?php

use App\Models\AgentSetting;
use App\Services\AI\ReviewRavenPrompt;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Agent Settings')] class extends Component {
    public string $extraInstructions = '';
    public string $min_severity = 'info';
    public int $max_inline_comments = 10;
    public string $ignored_paths = '';
    public string $review_event = 'COMMENT';
    public string $language = 'en';
    public bool $auto_review = true;
    public string $allowed_command_users = '';

    public function mount(): void
    {
        $s = AgentSetting::firstOrCreate(['user_id' => Auth::id()], ReviewRavenPrompt::agentDefaults());
        $this->authorize('view', $s);
        $this->extraInstructions = $s->extra_instructions ?? '';
        $this->min_severity = $s->min_severity?->value ?? 'info';
        $this->max_inline_comments = $s->max_inline_comments ?? 10;
        $this->ignored_paths = is_array($s->ignored_paths) ? implode("\n", $s->ignored_paths) : '';
        $this->review_event = $s->review_event?->value ?? 'COMMENT';
        $this->language = $s->language ?? 'en';
        $this->auto_review = (bool) ($s->auto_review ?? true);
        $allowed = $s->allowed_command_users;
        if (is_array($allowed)) {
            $this->allowed_command_users = implode("\n", $allowed);
        } elseif (is_string($allowed)) {
            $this->allowed_command_users = $allowed;
        }
    }

    public function save(): void
    {
        $this->authorize('update', AgentSetting::firstOrNew(['user_id' => Auth::id()]));
        $validated = $this->validate([
            'extraInstructions' => 'nullable|string',
            'min_severity' => 'required|in:info,warning,error',
            'max_inline_comments' => 'required|integer|min:0|max:100',
            'ignored_paths' => 'nullable|string',
            'review_event' => 'required|in:COMMENT,REQUEST_CHANGES',
            'language' => 'required|string|max:10',
            'auto_review' => 'boolean',
            'allowed_command_users' => 'nullable|string',
        ]);

        $paths = array_values(array_filter(array_map('trim', explode("\n", $validated['ignored_paths'] ?? ''))));

        $allowed = array_values(array_filter(array_map(
            fn ($v) => strtolower(ltrim(trim((string) $v), '@')),
            preg_split('/[,\n\r]+/', (string) ($validated['allowed_command_users'] ?? '')) ?: []
        )));

        AgentSetting::updateOrCreate(
            ['user_id' => Auth::id()],
            [
                'extra_instructions' => $validated['extraInstructions'] ?: null,
                'min_severity' => $validated['min_severity'],
                'max_inline_comments' => $validated['max_inline_comments'],
                'ignored_paths' => $paths,
                'review_event' => $validated['review_event'],
                'language' => $validated['language'],
                'auto_review' => (bool) $validated['auto_review'],
                'allowed_command_users' => $allowed,
            ]
        );

        Flux::toast(variant: 'success', text: __('Saved.'));
    }
}; ?>

<section class="w-full space-y-8">
    <x-ui.page-header
        :title="__('Agent Settings')"
        :description="__('Tune what gets reviewed and how findings are reported. The Review Raven output format stays fixed.')"
    />

    <form wire:submit="save" class="space-y-6">
        <flux:card>
            <x-ui.section
                :title="__('Review behavior')"
                :description="__('Controls which findings are published and how the review is submitted.')"
            >
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:select wire:model="min_severity" :label="__('Min severity')">
                        <option value="info">info</option>
                        <option value="warning">warning</option>
                        <option value="error">error</option>
                    </flux:select>
                    <flux:select wire:model="review_event" :label="__('Review event')">
                        <option value="COMMENT">COMMENT</option>
                        <option value="REQUEST_CHANGES">REQUEST_CHANGES</option>
                    </flux:select>
                    <flux:input wire:model="max_inline_comments" type="number" min="0" max="100" :label="__('Max inline comments')" />
                    <flux:input wire:model="language" :label="__('Language')" placeholder="en" />
            <flux:switch wire:model="auto_review" :label="__('Auto-review on update')" />
                </div>
            </x-ui.section>
        </flux:card>

        <flux:card>
            <x-ui.section
                :title="__('Extra context')"
                :description="__('Optional instructions and paths that are added on top of the fixed Review Raven style.')"
            >
                <div class="space-y-4">
                    <flux:textarea
                        wire:model="extraInstructions"
                        :label="__('Extra instructions (optional)')"
                        :description="__('Added on top of the Review Raven style, e.g. skip docs/ or apply repository rules. It never changes the output format.')"
                        rows="4"
                    />
                    <flux:textarea
                        wire:model="ignored_paths"
                        :label="__('Ignored paths')"
                        :description="__('One path per line. Files matching these paths are skipped during review.')"
                        rows="4"
                        placeholder="vendor/&#10;node_modules/"
                    />
                    <flux:textarea
                        wire:model="allowed_command_users"
                        :label="__('Allowed command users')"
                        :description="__('Comma or one per line. Lowercased, @ optional. Empty = anyone with write access.')"
                        rows="3"
                        placeholder="octocat&#10;another-user"
                    />
                </div>
            </x-ui.section>
        </flux:card>

        <div class="flex justify-end">
            <flux:button type="submit" variant="primary" icon="check">{{ __('Save settings') }}</flux:button>
        </div>
    </form>
</section>
