<?php

use App\Models\GithubConnection;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

test('replace token modal opens and closes after a successful replacement', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create([
        'token' => 'ghp_oldtoken123',
        'github_login' => 'old-login',
    ]);

    Http::fake([
        'https://api.github.com/user' => Http::response(['login' => 'new-login'], 200, ['X-OAuth-Scopes' => 'repo, read:org']),
    ]);

    $this->actingAs($user);

    Livewire::test('pages::github-connections.index')
        ->call('openReplace', $connection->id)
        ->assertSet('replacingId', $connection->id)
        ->assertSet('replacementToken', '')
        ->assertDispatched('modal-show', name: 'replace-token')
        ->set('replacementToken', 'ghp_newtoken123')
        ->call('replaceToken')
        ->assertSet('replacingId', null)
        ->assertSet('replacementToken', '')
        ->assertDispatched('modal-close', name: 'replace-token');

    $connection->refresh();

    expect($connection->token)->toBe('ghp_newtoken123')
        ->and($connection->github_login)->toBe('new-login')
        ->and($connection->scopes)->toBe(['repo', 'read:org']);
});

test('delete connection modal opens and closes after deleting', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create();

    $this->actingAs($user);

    Livewire::test('pages::github-connections.index')
        ->call('openDelete', $connection->id)
        ->assertSet('deletingId', $connection->id)
        ->assertDispatched('modal-show', name: 'delete-connection')
        ->call('confirmDelete')
        ->assertSet('deletingId', null)
        ->assertDispatched('modal-close', name: 'delete-connection');

    $this->assertDatabaseMissing('github_connections', ['id' => $connection->id]);
});

test('connections stop polling when no repository can change', function () {
    $user = User::factory()->create();
    GithubConnection::factory()->for($user)->create();

    $this->actingAs($user);

    Livewire::test('pages::github-connections.index')
        ->assertDontSeeHtml('wire:poll')
        ->assertSee('Idle · updates paused');
});
