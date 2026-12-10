<?php

use App\Jobs\ReviewPullRequestJob;
use App\Models\AgentSetting;
use App\Models\PullRequest;
use App\Services\AI\AiReviewService;
use App\Services\AI\ReviewRavenPrompt;
use App\Services\ReviewPublisher;

it('defines the standard single-body Review Raven prompt', function () {
    $prompt = ReviewRavenPrompt::PROMPT;

    expect($prompt)
        ->toContain('You are Review Raven')
        ->toContain('🐦‍⬛')
        ->toContain('## Scope: diff first')
        ->toContain('`+` lines')
        ->toContain('Versión v{N}')
        ->toContain('UTC')
        ->toContain('{sha7}')
        ->toContain('Accionables {N}')
        ->toContain('PR Reviewer Guide')
        ->toContain('Estimated effort')
        ->toContain('🔵🔵⚪⚪⚪ (2/5)')
        ->toContain('score')
        ->toContain('estimated_effort')
        ->toContain('relevant_tests')
        ->toContain('possible_issues')
        ->toContain('security_concerns')
        ->toContain('key_issues_to_review')
        ->toContain('<details>')
        ->toContain('Proposed fix')
        ->toContain('```suggestion')
        ->toContain('Prompt global')
        ->toContain('```prompt')
        ->toContain('Outside diff')
        ->toContain('Duplicate')
        ->toContain('Minor')
        ->toContain('Nitpick')
        ->toContain('error')
        ->toContain('warning')
        ->toContain('info')
        ->toContain('path:line')
        ->toContain('PUT')
        ->not->toContain('inline')
        ->not->toContain('```yaml');
});

it('uses the standard prompt as the default agent instructions', function () {
    $defaults = ReviewRavenPrompt::agentDefaults();

    expect($defaults['instructions'])->toBe(ReviewRavenPrompt::PROMPT)
        ->and(ReviewRavenPrompt::defaultInstructions())->toBe(ReviewRavenPrompt::PROMPT);
});

it('composes the system prompt with runtime settings', function () {
    $settings = new AgentSetting([
        'instructions' => null,
        'language' => 'es',
        'min_severity' => 'warning',
    ]);

    $system = ReviewRavenPrompt::system($settings);

    expect($system)
        ->toContain('You are Review Raven')
        ->toContain('Language: es')
        ->toContain('Minimum severity: warning')
        ->toContain('Maximum findings: '.ReviewRavenPrompt::MAX_FINDINGS);
});

it('creates new agent settings with the standard prompt', function () {
    $pullRequest = PullRequest::factory()->create([
        'head_sha' => 'abc123',
        'last_reviewed_sha' => 'oldsha',
        'review_status' => 'pending',
    ]);

    try {
        (new ReviewPullRequestJob($pullRequest->id))->handle(
            app(AiReviewService::class),
            app(ReviewPublisher::class),
        );
    } catch (RuntimeException) {
        // No AI provider is configured in this test.
    }

    expect(AgentSetting::query()->first()?->instructions)->toBe(ReviewRavenPrompt::PROMPT);
});
