<?php

use App\Jobs\PollPrCommandsJob;
use App\Jobs\PollRepositoryJob;
use App\Models\Repository;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function () {
    Repository::query()
        ->where('is_active', true)
        ->where(function ($q) {
            $q->whereNull('paused_until')->orWhere('paused_until', '<=', now());
        })
        ->chunkById(100, function ($repos) {
            foreach ($repos as $repo) {
                if ($repo->last_polled_at === null || $repo->last_polled_at->lte(now()->subMinutes($repo->poll_interval_minutes))) {
                    PollRepositoryJob::dispatch($repo->id)->onQueue('polling');
                }
            }
        });
})->everyMinute()->name('poll-repositories')->withoutOverlapping();

Schedule::call(function () {
    Repository::query()
        ->where('is_active', true)
        ->where(function ($q) {
            $q->whereNull('paused_until')->orWhere('paused_until', '<=', now());
        })
        ->chunkById(100, function ($repos) {
            foreach ($repos as $repo) {
                PollPrCommandsJob::dispatch($repo->id)->onQueue('polling');
            }
        });
})->everyMinute()->name('poll-pr-commands')->withoutOverlapping();
