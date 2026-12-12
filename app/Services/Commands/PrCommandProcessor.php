<?php

namespace App\Services\Commands;

use App\Enums\PullRequestState;
use App\Models\AgentSetting;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Services\AI\ReviewRavenPrompt;
use App\Services\GitHub\GitHubCommentService;
use App\Services\GitHub\PullRequestSyncService;
use Illuminate\Support\Facades\Cache;

class PrCommandProcessor
{
    public function __construct(
        private CommandParser $parser,
        private CommandStateService $state,
        private HelpCommandHandler $help,
        private UpdateCommandHandler $update,
        private AskCommandHandler $ask,
    ) {}

    public function run(int $repositoryId): void
    {
        $repository = Repository::with('githubConnection')->find($repositoryId);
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
        $parts = explode('/', (string) $repository->full_name, 2);
        $owner = $parts[0];
        $repo = $parts[1] ?? '';

        $pullRequests = PullRequest::where('repository_id', $repository->id)
            ->where('state', PullRequestState::Open)
            ->get();

        $commentService = app()->bound(GitHubCommentService::class)
            ? app(GitHubCommentService::class)
            : new GitHubCommentService($token);

        foreach ($pullRequests as $pr) {
            // Recover a row that vanished between the query and this run; the
            // update handler needs a persisted PR id to dispatch a review.
            $persisted = app(PullRequestSyncService::class)->ensure($pr);
            if (! $persisted instanceof PullRequest) {
                continue;
            }
            $pr = $persisted;

            $sinceId = (int) ($this->state->lastCommentId($pr->id) ?? 0);
            try {
                $comments = $commentService->listIssueComments($owner, $repo, $pr->number, sinceId: $sinceId);
            } catch (\Throwable $e) {
                if ($this->isRateLimited($e)) {
                    $repository->update(['paused_until' => now()->addMinutes((int) config('reviewraven.rate_limit_pause_minutes', 10)), 'last_error' => 'Rate limited']);
                }

                return;
            }
            foreach ($comments as $comment) {
                $commentId = (string) ($comment['id'] ?? '');
                if ($commentId === '' || $this->state->isProcessed($pr->id, $commentId)) {
                    continue;
                }

                $author = (string) ($comment['user']['login'] ?? '');
                if (str_ends_with(strtolower($author), '[bot]')) {
                    $this->state->markProcessed($pr->id, $commentId);

                    continue;
                }

                $parsed = $this->parser->parse((string) ($comment['body'] ?? ''));
                if ($parsed === null) {
                    $this->state->markProcessed($pr->id, $commentId);

                    continue;
                }

                $assoc = (string) ($comment['author_association'] ?? '');
                if (! in_array($assoc, ['OWNER', 'MEMBER', 'COLLABORATOR'], true)) {
                    $this->state->markProcessed($pr->id, $commentId);

                    continue;
                }

                $perm = $assoc === 'OWNER' ? 'admin' : Cache::remember(
                    "collab_perm:{$owner}:{$repo}:{$author}",
                    300,
                    fn () => $commentService->collaboratorPermission($owner, $repo, $author)
                );
                if (! in_array($perm, ['write', 'maintain', 'admin'], true)) {
                    $this->state->markProcessed($pr->id, $commentId);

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
                    $this->state->markProcessed($pr->id, $commentId);

                    continue;
                }

                $commentService->addEyesReaction($owner, $repo, $commentId);

                if ($parsed['command'] === 'help') {
                    $this->help->handle($commentService, $owner, $repo, $pr->number);
                } elseif ($parsed['command'] === 'update') {
                    // The row may have been removed while listing comments.
                    $resolved = app(PullRequestSyncService::class)->ensure($pr);
                    if ($resolved instanceof PullRequest) {
                        $pr = $resolved;
                        $this->update->handle($pr);
                    }
                } elseif ($parsed['command'] === 'ask') {
                    try {
                        $this->ask->handle($pr, trim((string) $parsed['args']), $comment, $owner, $repo, $author, (string) $token, $commentService, $repository);
                    } catch (\Throwable $e) {
                        if ($this->isRateLimited($e)) {
                            $repository->update(['paused_until' => now()->addMinutes((int) config('reviewraven.rate_limit_pause_minutes', 10)), 'last_error' => 'Rate limited']);
                        }

                        return;
                    }
                }

                $this->state->markProcessed($pr->id, $commentId);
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
}
