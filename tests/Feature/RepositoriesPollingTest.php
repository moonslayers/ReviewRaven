<?php

use App\Models\GithubConnection;
use App\Models\Repository;
use App\Models\User;
use Livewire\Livewire;

test('repositories keep the search term and results after a poll refresh', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();
    Repository::factory()->for($connection)->create(['full_name' => 'acme/rocket', 'is_active' => true]);
    Repository::factory()->for($connection)->create(['full_name' => 'other/thing', 'is_active' => true]);

    $this->actingAs($user);

    Livewire::test('pages::repositories.index')
        ->assertSeeHtml('wire:poll.5s.visible')
        ->assertSeeHtml('wire:model.live.debounce.300ms="search"')
        ->set('search', 'acme')
        ->assertSee('acme/rocket')
        ->assertDontSee('other/thing')
        ->call('$refresh')
        ->assertSet('search', 'acme')
        ->assertSee('acme/rocket')
        ->assertDontSee('other/thing');
});

test('repositories stop polling when no repository is active', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();
    Repository::factory()->for($connection)->create(['is_active' => false]);

    $this->actingAs($user);

    Livewire::test('pages::repositories.index')
        ->assertDontSeeHtml('wire:poll')
        ->assertSee('Idle · updates paused');
});

test('repositories stop polling while every active repository is paused', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();
    Repository::factory()->for($connection)->create([
        'is_active' => true,
        'paused_until' => now()->addHour(),
    ]);

    $this->actingAs($user);

    Livewire::test('pages::repositories.index')
        ->assertDontSeeHtml('wire:poll');
});
