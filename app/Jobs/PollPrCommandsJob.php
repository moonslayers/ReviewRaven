<?php

namespace App\Jobs;

use App\Services\Commands\AskCommandHandler;
use App\Services\Commands\CommandParser;
use App\Services\Commands\CommandStateService;
use App\Services\Commands\HelpCommandHandler;
use App\Services\Commands\PrCommandProcessor;
use App\Services\Commands\UpdateCommandHandler;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PollPrCommandsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public function __construct(public int $repositoryId)
    {
        $this->tries = (int) config('reviewraven.job_tries', 1);
        $this->timeout = (int) config('reviewraven.job_timeout', 600);
    }

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    public function handle(CommandParser $parser, CommandStateService $state, HelpCommandHandler $help, UpdateCommandHandler $update, AskCommandHandler $ask): void
    {
        $processor = new PrCommandProcessor(
            $parser,
            $state,
            $help,
            $update,
            $ask,
        );

        $processor->run($this->repositoryId);
    }
}
