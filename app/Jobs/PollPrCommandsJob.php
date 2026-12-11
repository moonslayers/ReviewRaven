<?php

namespace App\Jobs;

use App\Models\AgentSetting;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Services\AI\AiAskService;
use App\Services\AI\AiReviewService;
use App\Services\AI\ReviewRavenPrompt;
use App\Services\Commands\CommandParser;
use App\Services\Commands\CommandStateService;
use App\Services\GitHub\GitHubCommentService;
use App\Services\GitHub\GitHubFileService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PollPrCommandsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $repositoryId) {}

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    public function handle(CommandParser $parser, CommandStateService $state): void
    {
        $repository = Repository::with('githubConnection')->find($this->repositoryId);
        if (! $repository || ! $repository->is_active) {
            return;
        }
        if ($repository->paused_until && $repository->paused_until->isFuture()) {
            return;
        }

        $connection = $repository->githubConnection;
        $token = $connection?->token;
        if (! $token) {
            return;
        }
        [$owner, $repo] = explode('/', $repository->full_name, 2);

        $pullRequests = PullRequest::where('repository_id', $repository->id)
            ->where('state', 'open')
            ->get();

        $commentService = app()->bound(GitHubCommentService::class)
    ? app(GitHubCommentService::class)
    : new GitHubCommentService($token);

        foreach ($pullRequests as $pr) {
            $sinceId = (int) ($state->lastCommentId($pr->id) ?? 0);
            try {
                $comments = $commentService->listIssueComments($owner, $repo, $pr->number, sinceId: $sinceId);
            } catch (\Throwable $e) {
                if ($this->isRateLimited($e)) {
                    $repository->update(['paused_until' => now()->addMinutes(10), 'last_error' => 'Rate limited']);
                }

                return;
            }
            foreach ($comments as $comment) {
                $commentId = (string) ($comment['id'] ?? '');
                if ($commentId === '') {
                    continue;
                }
                if ($state->isProcessed($pr->id, $commentId)) {
                    continue;
                }

                $author = (string) ($comment['user']['login'] ?? '');
                if (str_ends_with(strtolower($author), '[bot]')) {
                    $state->markProcessed($pr->id, $commentId);

                    continue;
                }

                $parsed = $parser->parse((string) ($comment['body'] ?? ''));
                if ($parsed === null) {
                    $state->markProcessed($pr->id, $commentId);

                    continue;
                }

                $assoc = (string) ($comment['author_association'] ?? '');
                if (! in_array($assoc, ['OWNER', 'MEMBER', 'COLLABORATOR'], true)) {
                    $state->markProcessed($pr->id, $commentId);

                    continue;
                }

                if ($assoc === 'OWNER') {
                    $perm = 'admin';
                } else {
                    $perm = Cache::remember(
                        "collab_perm:{$owner}:{$repo}:{$author}",
                        300,
                        fn () => $commentService->collaboratorPermission($owner, $repo, $author)
                    );
                }
                if (! in_array($perm, ['write', 'maintain', 'admin'], true)) {
                    $state->markProcessed($pr->id, $commentId);

                    continue;
                }

                if (! isset($settingsCache)) {
                    $settingsCache = null;
                    $pr->loadMissing('repository.githubConnection');
                    $connection = $pr->repository->githubConnection;
                    $user = $connection?->user;
                    $settingsCache = $user ? AgentSetting::firstOrNew(['user_id' => $user->id], ReviewRavenPrompt::agentDefaults()) : null;
                }
                $allowed = ($settingsCache !== null ? $settingsCache->allowed_command_users : null) ?? [];
                if (is_string($allowed)) {
                    $allowed = array_filter(array_map('trim', preg_split('/[,\n\r]+/', $allowed) ?: []));
                }
                $allowed = array_map(fn ($v) => strtolower(ltrim(trim((string) $v), '@')), $allowed);
                $allowed = array_values(array_filter($allowed));
                if ($allowed !== [] && ! in_array(strtolower(ltrim($author, '@')), $allowed, true)) {
                    \Log::info('PollPrCommandsJob: command ignored (not allowlisted)', ['author' => $author]);
                    $state->markProcessed($pr->id, $commentId);

                    continue;
                }

                $commentService->addEyesReaction($owner, $repo, $commentId);

                if ($parsed['command'] === 'help') {
                    $commentService->publishReply($owner, $repo, $pr->number, $this->helpText());
                } elseif ($parsed['command'] === 'update') {
                    ReviewPullRequestJob::dispatch($pr->id, true)->onQueue('reviews');
                } elseif ($parsed['command'] === 'ask') {
                    $question = trim($parsed['args']);
                    if ($question === '') {
                        $commentService->publishReply($owner, $repo, $pr->number, 'Please provide a question: `/ask <question>`.');
                    } else {
                        $pr->loadMissing('repository.githubConnection');
                        $connection = $pr->repository->githubConnection;
                        $token = $connection->token ?? $token;
                        $github = new GitHubFileService($token);
                        $user = $connection?->user;
                        $settings = $user ? AgentSetting::firstOrNew(['user_id' => $user->id], ReviewRavenPrompt::agentDefaults()) : new AgentSetting(ReviewRavenPrompt::agentDefaults());
                        if (! $settings->exists) {
                            $settings->save();
                        }
                        $providers = app(AiReviewService::class)->providersFor($pr);
                        $provider = $providers->first();
                        $ask = app(AiAskService::class);
                        try {
                            $threadComments = $commentService->listIssueComments($owner, $repo, $pr->number);
                        } catch (\Throwable $e) {
                            if ($this->isRateLimited($e)) {
                                $repository->update(['paused_until' => now()->addMinutes(10), 'last_error' => 'Rate limited']);
                            }

                            return;
                        }
                        $thread = '';
                        foreach ($threadComments as $c) {
                            $thread .= (string) ($c['body'] ?? '')."\n\n";
                        }
                        if (mb_strlen($thread) > 8000) {
                            $thread = mb_substr($thread, -8000);
                        }
                        $run = null;
                        if ($provider) {
                            $run = ReviewRun::create([
                                'pull_request_id' => $pr->id,
                                'ai_provider_id' => $provider->id,
                                'model' => $provider->model,
                                'status' => 'running',
                                'head_sha' => $pr->head_sha,
                                'started_at' => now(),
                            ]);
                        }
                        try {
                            $answer = $provider ? $ask->ask($pr, $settings, $provider, $github, $question, $thread) : '';
                            if (trim($answer) === '') {
                                $answer = 'No answer generated.';
                            }
                            if ($run) {
                                $run->update(['status' => 'completed', 'finished_at' => now()]);
                            }
                        } catch (\Throwable $e) {
                            \Log::error('PollPrCommandsJob ask failed', ['error' => $e->getMessage()]);
                            $answer = 'Sorry, I could not answer. Please try again later.';
                            if ($run) {
                                $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
                            }
                        }
                        $username = $author !== '' ? '@'.$author : '@unknown';
                        $original = (string) ($comment['body'] ?? '');
                        if (mb_strlen($original) > 500) {
                            $original = mb_substr($original, 0, 500).'…';
                        }
                        $link = (string) ($comment['html_url'] ?? "https://github.com/{$owner}/{$repo}/issues/{$pr->number}#issuecomment-{$commentId}");
                        $quote = "> {$username} ([#{$commentId}]({$link})):\n> ".str_replace("\n", "\n> ", trim($original));
                        $commentService->publishReply($owner, $repo, $pr->number, $quote."\n\n".$answer);
                    }
                }

                $state->markProcessed($pr->id, $commentId);
            }
        }
    }

    private function isRateLimited(\Throwable $e): bool
    {
        $status = null;
        if (property_exists($e, 'response') && $e->response !== null) {
            $status = $e->response->status();
        } elseif (method_exists($e, 'response') && $e->response() !== null) {
            $status = $e->response()->status();
        }

        if (in_array($status, [403, 429], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'rate limit') || str_contains($message, 'api rate limit exceeded') || str_contains($message, 'secondary rate limit');
    }

    private function helpText(): string
    {
        return "ReviewRaven commands (first line of a comment)\n\n"
            ."| Command | Description |\n|---|---|\n"
            ."| `/help` | Show available commands |\n"
            ."| `/update` | Force a new review (bypasses auto-review OFF) |\n"
            ."| `/ask <question>` | Ask a question about the PR |\n\n"
            ."Note: automatic review is ON by default; per-repo override / global setting. Use `/update` to trigger manually.\n";
    }
}
