<?php

namespace App\Services;

use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\Reviews\GitHubReviewClient;
use App\Services\Reviews\ReviewCommentStore;
use App\Services\Reviews\ReviewMarkdownRenderer;
use Illuminate\Support\Facades\DB;

class ReviewPublisher
{
    public bool $published = false;

    public function __construct(
        private ReviewMarkdownRenderer $renderer,
        private ReviewCommentStore $store,
        private GitHubReviewClient $github,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<string, mixed>
     */
    public function publish(PullRequest $pullRequest, string $token, string $summary, array $findings, string $event, int $maxInline): array
    {
        return $this->publishInitial($pullRequest, $token, $summary, $findings, $event, $maxInline);
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @param  array<string, mixed>  $guide
     * @return array<string, mixed>
     */
    public function publishInitial(PullRequest $pullRequest, string $token, string $summary, array $findings, string $event, int $maxInline, ?ReviewRun $run = null, ?int $version = null, array $guide = []): array
    {
        [$owner, $repo] = explode('/', $pullRequest->repository->full_name, 2);

        $this->published = false;
        $findings = $this->store->prepareFindings($findings);
        $version = $this->store->reserveVersion($pullRequest, false);

        $maxBody = (int) config('reviewraven.truncation_max_body_chars', 60000);
        while (true) {
            $body = $this->renderer->composeBody($version, (string) $pullRequest->head_sha, $summary, $findings, null, $guide);
            if (mb_strlen($body) <= $maxBody || $findings === []) {
                $body = mb_substr($body, 0, $maxBody);
                break;
            }
            array_pop($findings);
        }

        $review = $this->github->createReview($token, $owner, $repo, $pullRequest->number, $body, $event);

        $this->published = true;
        $this->store->persistReviewId($pullRequest, $review, $run);

        DB::transaction(function () use ($pullRequest, $findings, $run): void {
            foreach ($findings as $finding) {
                $this->store->createFindingComment($pullRequest, $finding, $run);
            }
        });

        return $review;
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @param  array<string, mixed>  $guide
     * @return array<string, mixed>
     */
    public function publishUpdate(PullRequest $pullRequest, string $token, string $summary, array $findings, string $event, int $maxInline, ?ReviewRun $run = null, ?int $version = null, array $guide = []): array
    {
        if (blank($pullRequest->github_review_id)) {
            return $this->publishInitial($pullRequest, $token, $summary, $findings, $event, $maxInline, $run, $version, $guide);
        }

        [$owner, $repo] = explode('/', $pullRequest->repository->full_name, 2);

        $this->published = false;
        $findings = $this->store->prepareFindings($findings);
        $version = $this->store->reserveVersion($pullRequest, true);

        $diff = [];
        $maxBody = (int) config('reviewraven.truncation_max_body_chars', 60000);
        while (true) {
            $currentDiff = $this->store->diffAgainstActive($pullRequest, $findings);
            $body = $this->renderer->composeBody($version, (string) $pullRequest->head_sha, $summary, $findings, [
                'previous' => max(1, $version - 1),
                'new' => array_map(fn (array $finding) => $this->renderer->findingKey($finding), $currentDiff['new']),
                'persistent' => array_map(fn (array $pair) => $this->renderer->findingKey($pair[1]), $currentDiff['matched']),
                'resolved' => $currentDiff['resolved']->map(fn ($comment) => $this->renderer->commentKey($comment))->values()->all(),
            ], $guide);
            if (mb_strlen($body) <= $maxBody || $findings === []) {
                $body = mb_substr($body, 0, $maxBody);
                $diff = $currentDiff;
                break;
            }
            array_pop($findings);
        }

        $review = $this->github->updateReview($token, $owner, $repo, $pullRequest->number, (string) $pullRequest->github_review_id, $body);

        $this->published = true;

        DB::transaction(function () use ($pullRequest, $diff, $run): void {
            $this->store->applyUpdate($pullRequest, $diff, $run);
        });

        return $review;
    }
}
