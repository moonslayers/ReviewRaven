<?php

use App\Models\AgentSetting;
use App\Services\AI\ReviewRavenPrompt;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Agent Settings')] class extends Component {
    public string $outputStyle = '';
    public string $extraInstructions = '';
    public string $min_severity = 'info';
    public int $max_inline_comments = 10;
    public string $ignored_paths = '';
    public string $review_event = 'COMMENT';
    public string $language = 'en';

    public function mount(): void
    {
        $s = AgentSetting::firstOrCreate(['user_id' => Auth::id()], ReviewRavenPrompt::agentDefaults());
        $this->outputStyle = ReviewRavenPrompt::PROMPT;
        $this->extraInstructions = $s->extra_instructions ?? '';
        $this->min_severity = $s->min_severity ?? 'info';
        $this->max_inline_comments = $s->max_inline_comments ?? 10;
        $this->ignored_paths = is_array($s->ignored_paths) ? implode("\n", $s->ignored_paths) : '';
        $this->review_event = $s->review_event ?? 'COMMENT';
        $this->language = $s->language ?? 'en';
    }

    public function save(): void
    {
        $validated = $this->validate([
            'extraInstructions' => 'nullable|string',
            'min_severity' => 'required|in:info,warning,error',
            'max_inline_comments' => 'required|integer|min:0|max:100',
            'ignored_paths' => 'nullable|string',
            'review_event' => 'required|in:COMMENT,REQUEST_CHANGES',
            'language' => 'required|string|max:10',
        ]);

        $paths = array_values(array_filter(array_map('trim', explode("\n", $validated['ignored_paths'] ?? ''))));

        AgentSetting::updateOrCreate(
            ['user_id' => Auth::id()],
            [
                'extra_instructions' => $validated['extraInstructions'] ?: null,
                'min_severity' => $validated['min_severity'],
                'max_inline_comments' => $validated['max_inline_comments'],
                'ignored_paths' => $paths,
                'review_event' => $validated['review_event'],
                'language' => $validated['language'],
            ]
        );

        Flux::toast(variant: 'success', text: __('Saved.'));
    }
}; ?>

<section class="w-full space-y-6">
    <flux:heading level="2">{{ __('Agent Settings') }}</flux:heading>
    <form wire:submit="save" class="space-y-4">
        <flux:textarea :value="$outputStyle" :label="__('Output style (Review Raven, fixed)')" readonly rows="6" />
        <flux:textarea wire:model="extraInstructions" :label="__('Extra instructions (optional)')" :description="__('Added on top of the Review Raven style, e.g. skip docs/ or apply repository rules. It never changes the output format.')" rows="4" />
        <flux:select wire:model="min_severity" :label="__('Min Severity')">
            <option value="info">info</option>
            <option value="warning">warning</option>
            <option value="error">error</option>
        </flux:select>
        <flux:input wire:model="max_inline_comments" type="number" :label="__('Max Inline Comments')" />
        <flux:textarea wire:model="ignored_paths" :label="__('Ignored Paths (one per line)')" />
        <flux:select wire:model="review_event" :label="__('Review Event')">
            <option value="COMMENT">COMMENT</option>
            <option value="REQUEST_CHANGES">REQUEST_CHANGES</option>
        </flux:select>
        <flux:input wire:model="language" :label="__('Language')" />
        <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
    </form>
</section>
