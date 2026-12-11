<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard.index')->name('dashboard');
    Route::livewire('github-connections', 'pages::github-connections.index')->name('github-connections.index');
    Route::livewire('repositories', 'pages::repositories.index')->name('repositories.index');
    Route::livewire('review-history', 'pages::review-history.index')->name('review-history.index');
});

require __DIR__.'/settings.php';
