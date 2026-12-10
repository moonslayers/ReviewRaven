<?php

use App\Models\AgentSetting;
use App\Models\User;
use App\Services\AI\ReviewRavenPrompt;
use Livewire\Livewire;

test('agent settings is linked from the platform menu', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee(route('agent-settings.edit'))
        ->assertSee('Agent Settings');
});

test('extra instructions are persisted from the agent settings page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::agent-settings.index')
        ->assertSet('outputStyle', ReviewRavenPrompt::PROMPT)
        ->set('extraInstructions', 'Do not review docs/. Follow the repository conventions.')
        ->call('save')
        ->assertHasNoErrors();

    $settings = AgentSetting::query()->where('user_id', $user->id)->firstOrFail();

    expect($settings->extra_instructions)->toBe('Do not review docs/. Follow the repository conventions.')
        ->and($settings->instructions)->toBe(ReviewRavenPrompt::PROMPT);
});

test('extra instructions are appended to the fixed output style', function () {
    $settings = new AgentSetting([
        'instructions' => 'Replace the whole format with a free-form answer.',
        'extra_instructions' => 'Skip docs/ and prefer the existing helpers.',
        'language' => 'en',
        'min_severity' => 'info',
    ]);

    $system = ReviewRavenPrompt::system($settings);

    expect($system)
        ->toContain('You are Review Raven')
        ->toContain('## Output contract')
        ->toContain('Return ONLY valid JSON')
        ->toContain('## Additional reviewer instructions')
        ->toContain('Skip docs/ and prefer the existing helpers.')
        ->not->toContain('Replace the whole format with a free-form answer.');
});
