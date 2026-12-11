<?php

namespace App\Services\Commands;

use App\Enums\ReviewRunStatus;
use App\Models\AgentSetting;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Services\AI\AiAskService;
use App\Services\AI\AiReviewService;
use App\Services\AI\ReviewRavenPrompt;
use App\Services\GitHub\GitHubCommentService;
use App\Services\GitHub\GitHubFileService;

class AskCommandHandler
{
    public function __construct(private AiAskService $ask, private AiReviewService $aiReview) {}

    /**
     * @param  array<string, mixed>  $comment
     */
    public function handle(
        PullRequest $pr,
        string $question,
        array $comment,
        string $owner,
        string $repo,
        string $author,
        string $token,
        GitHubCommentService $commentService,
        Repository $repository,
    ): void {
        if ($question === '') {
            $commentService->publishReply($owner, $repo, $pr->number, 'Please provide a question: `/ask <question>`.');

            return;
        }

        $pr->loadMissing('repository.githubConnection');
        $connection = $pr->repository->githubConnection;
        $token = $connection->token ?? $token;
        $github = new GitHubFileService($token);
        $user = $connection?->user;
        $settings = $user ? AgentSetting::firstOrCreate(['user_id' => $user->id], ReviewRavenPrompt::agentDefaults()) : new AgentSetting(ReviewRavenPrompt::agentDefaults());
        $providers = $this->aiReview->providersFor($pr);
        $provider = $providers->first();
        try {
            $threadComments = $commentService->listIssueComments($owner, $repo, $pr->number);
        } catch (\Throwable $e) {
            throw $e;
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
                'status' => ReviewRunStatus::Running,
                'head_sha' => $pr->head_sha,
                'started_at' => now(),
            ]);
        }
        try {
            $answer = $provider ? $this->ask->ask($pr, $settings, $provider, $github, $question, $thread) : '';
            if (trim($answer) === '') {
                $answer = 'No answer generated.';
            }
            if ($run) {
                $run->update(['status' => ReviewRunStatus::Completed, 'finished_at' => now()]);
            }
        } catch (\Throwable $e) {
            \Log::error('PollPrCommandsJob ask failed', ['error' => $e->getMessage()]);
            $answer = 'Sorry, I could not answer. Please try again later.';
            if ($run) {
                $run->update(['status' => ReviewRunStatus::Failed, 'error' => $e->getMessage(), 'finished_at' => now()]);
            }
        }
        $username = $author !== '' ? '@'.$author : '@unknown';
        $original = (string) ($comment['body'] ?? '');
        if (mb_strlen($original) > 500) {
            $original = mb_substr($original, 0, 500).'…';
        }
        $commentId = (string) ($comment['id'] ?? '');
        $link = (string) ($comment['html_url'] ?? "https://github.com/{$owner}/{$repo}/issues/{$pr->number}#issuecomment-{$commentId}");
        $quote = "> {$username} ([#{$commentId}]({$link})):\n> ".str_replace("\n", "\n> ", trim($original));
        $commentService->publishReply($owner, $repo, $pr->number, $quote."\n\n".$answer);
    }
}
