<?php

use App\Models\GithubConnection;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('dashboard shows live stats and latest runs for the authenticated user', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();
    $repository = Repository::factory()->for($connection)->create(['full_name' => 'acme/rocket', 'is_active' => true]);
    $pullRequest = PullRequest::factory()->for($repository)->create(['number' => 42]);

    ReviewRun::factory()->for($pullRequest)->create([
        'status' => 'running',
        'tokens_in' => 1200,
        'tokens_out' => 300,
    ]);
    ReviewRun::factory()->for($pullRequest)->create(['status' => 'completed']);
    ReviewRun::factory()->for($pullRequest)->create(['status' => 'failed']);

    $this->actingAs($user);

    Livewire::withoutLazyLoading()
        ->test('pages::dashboard.index')
        ->assertSee('acme/rocket')
        ->assertSee('#42')
        ->assertSee('Running')
        ->assertSee('Failed')
        ->assertSee('1.2k')
        ->assertSeeHtml('wire:poll.visible.5s="refresh"');
});

test('dashboard pauses polling when no runs are active', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();
    $repository = Repository::factory()->for($connection)->create();
    $pullRequest = PullRequest::factory()->for($repository)->create();
    ReviewRun::factory()->for($pullRequest)->create(['status' => 'completed']);

    $this->actingAs($user);

    Livewire::withoutLazyLoading()
        ->test('pages::dashboard.index')
        ->assertDontSeeHtml('wire:poll');
});

test('dashboard only lists runs from the authenticated user', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $otherConnection = GithubConnection::factory()->for($other)->create();
    $otherRepository = Repository::factory()->for($otherConnection)->create(['full_name' => 'other/private']);
    $otherPullRequest = PullRequest::factory()->for($otherRepository)->create();
    ReviewRun::factory()->for($otherPullRequest)->create(['status' => 'failed']);

    $this->actingAs($user);

    Livewire::withoutLazyLoading()
        ->test('pages::dashboard.index')
        ->assertDontSee('other/private')
        ->assertSee('Sin actividad reciente');
});
