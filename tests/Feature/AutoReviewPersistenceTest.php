<?php

use App\Models\AgentSetting;
use App\Models\GithubConnection;
use App\Models\PrCommandState;
use App\Models\PullRequest;
use App\Models\Repository;
use Carbon\CarbonInterface;

it('keeps auto review enabled by default', function () {
    $repository = Repository::factory()->create();

    expect($repository->auto_review_on_update)->toBeNull()
        ->and($repository->shouldAutoReviewOnUpdate())->toBeTrue();
});

it('lets the repository override the global auto review setting', function () {
    $repository = Repository::factory()->create(['auto_review_on_update' => false]);

    expect($repository->shouldAutoReviewOnUpdate(new AgentSetting(['auto_review' => true])))->toBeFalse();
});

it('falls back to the agent setting when the repository has no override', function () {
    $repository = Repository::factory()->create();

    expect($repository->shouldAutoReviewOnUpdate(new AgentSetting(['auto_review' => false])))->toBeFalse();
});

it('preserves a null override when the repository is reloaded from the database', function () {
    $repository = Repository::factory()->create(['auto_review_on_update' => null]);

    $reloaded = $repository->fresh();

    expect($reloaded->auto_review_on_update)->toBeNull()
        ->and($reloaded->getRawOriginal('auto_review_on_update'))->toBeNull();
});

it('keeps the override tri-state when it is assigned', function () {
    $repository = Repository::factory()->create();

    $repository->auto_review_on_update = false;
    expect($repository->auto_review_on_update)->toBeFalse();

    $repository->auto_review_on_update = null;
    expect($repository->auto_review_on_update)->toBeNull();
});

it('lets the repository force auto review on when the agent setting disables it', function () {
    $repository = Repository::factory()->create(['auto_review_on_update' => true]);

    expect($repository->shouldAutoReviewOnUpdate(new AgentSetting(['auto_review' => false])))->toBeTrue();
});

it('inherits the persisted agent setting of the connection owner', function () {
    $connection = GithubConnection::factory()->create();
    AgentSetting::factory()->create(['user_id' => $connection->user_id, 'auto_review' => false]);
    $repository = Repository::factory()->create([
        'github_connection_id' => $connection->id,
        'auto_review_on_update' => null,
    ]);

    $settings = AgentSetting::query()->where('user_id', $connection->user_id)->first();

    expect($repository->shouldAutoReviewOnUpdate($settings))->toBeFalse();
});

it('defaults the agent setting auto review to true', function () {
    expect((new AgentSetting)->auto_review)->toBeTrue();
});

it('deduplicates processed commands by github comment id', function () {
    $pullRequest = PullRequest::factory()->create();

    $state = PrCommandState::factory()->create([
        'pull_request_id' => $pullRequest->id,
        'github_comment_id' => '987654',
    ]);

    $same = PrCommandState::firstOrCreate(
        ['github_comment_id' => '987654'],
        ['pull_request_id' => $pullRequest->id],
    );

    expect($same->is($state))->toBeTrue()
        ->and($same->last_seen)->toBeInstanceOf(CarbonInterface::class);
});
