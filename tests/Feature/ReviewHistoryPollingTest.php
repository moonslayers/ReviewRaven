<?php

use App\Models\GithubConnection;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use Livewire\Livewire;

test('review history keeps filters and page after a poll refresh', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();
    $repository = Repository::factory()->for($connection)->create();

    $pullRequests = collect(range(1, 17))
        ->map(fn (int $index) => PullRequest::factory()->for($repository)->create(['number' => 1000 + $index]));

    $pullRequests->take(16)->each(
        fn (PullRequest $pullRequest) => ReviewRun::factory()->for($pullRequest)->create(['status' => 'completed'])
    );

    ReviewRun::factory()->for($pullRequests->last())->create(['status' => 'running']);

    $this->actingAs($user);

    Livewire::test('pages::review-history.index')
        ->assertSeeHtml('wire:poll.10s.visible')
        ->set('statusFilter', 'completed')
        ->call('setPage', 2)
        ->assertSet('paginators.page', 2)
        ->assertSee('#1001')
        ->assertDontSee('#1002')
        ->call('$refresh')
        ->assertSet('statusFilter', 'completed')
        ->assertSet('paginators.page', 2)
        ->assertSee('#1001')
        ->assertDontSee('#1002');
});

test('review history stops polling when no run is active', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();
    $repository = Repository::factory()->for($connection)->create();
    $pullRequest = PullRequest::factory()->for($repository)->create();
    ReviewRun::factory()->for($pullRequest)->create(['status' => 'completed']);

    $this->actingAs($user);

    Livewire::test('pages::review-history.index')
        ->assertDontSeeHtml('wire:poll');
});
