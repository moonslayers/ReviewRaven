<?php

namespace App\Services\Reviews;

use App\Enums\ReviewCommentStatus;
use App\Models\PullRequest;
use App\Models\ReviewComment;
use App\Models\ReviewRun;
use App\Services\AI\ReviewRavenPrompt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReviewCommentStore
{
    public function __construct(private ReviewMarkdownRenderer $renderer) {}

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, array<string, mixed>>
     */
    public function prepareFindings(array $findings): array
    {
        $seen = [];
        $unique = [];
        foreach ($this->sortFindings($findings) as $finding) {
            $cause = 'cause:'.$this->renderer->findingCause($finding);
            $key = 'key:'.$this->renderer->findingKey($finding);
            if (isset($seen[$cause]) || isset($seen[$key])) {
                continue;
            }
            $seen[$cause] = true;
            $seen[$key] = true;
            $unique[] = $finding;
        }

        // config('reviewraven.max_findings') takes precedence over ReviewRavenPrompt::MAX_FINDINGS
        return array_slice($unique, 0, (int) config('reviewraven.max_findings', ReviewRavenPrompt::MAX_FINDINGS));
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, array<string, mixed>>
     */
    public function sortFindings(array $findings): array
    {
        $severityRank = ['info' => 1, 'warning' => 2, 'error' => 3];
        usort($findings, fn (array $a, array $b) => ($severityRank[$b['severity'] ?? 'info'] ?? 1) <=> ($severityRank[$a['severity'] ?? 'info'] ?? 1));

        return $findings;
    }

    public function reserveVersion(PullRequest $pullRequest, bool $isUpdate): int
    {
        return DB::transaction(function () use ($pullRequest, $isUpdate): int {
            $fresh = PullRequest::query()->whereKey($pullRequest->getKey())->lockForUpdate()->firstOrFail();
            $version = max($isUpdate ? 2 : 1, (int) $fresh->review_version + 1);
            $fresh->update(['review_version' => $version]);
            $pullRequest->setAttribute('review_version', $version);

            return $version;
        });
    }

    /**
     * @param  array<string, mixed>|null  $review
     */
    public function persistReviewId(PullRequest $pullRequest, ?array $review, ?ReviewRun $run): void
    {
        $reviewId = $review['id'] ?? null;
        if ($reviewId === null) {
            return;
        }
        $pullRequest->forceFill(['github_review_id' => (string) $reviewId])->save();
        $run?->update(['github_review_id' => $reviewId]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array{
     *     matched: array<int, array{0: ReviewComment, 1: array<string, mixed>}>,
     *     new: array<int, array<string, mixed>>,
     *     resolved: Collection<int, ReviewComment>,
     *     suppressed: array<int, array<string, mixed>>
     * }
     */
    public function diffAgainstActive(PullRequest $pullRequest, array $findings): array
    {
        $active = ReviewComment::query()
            ->where('pull_request_id', $pullRequest->id)
            ->where('status', ReviewCommentStatus::Active)
            ->orderBy('id')
            ->get();

        $byCause = [];
        $byKey = [];
        $byBody = [];
        foreach ($active as $comment) {
            if (filled($comment->cause_hash)) {
                $byCause[(string) $comment->cause_hash][] = $comment;
            }
            $byKey[$this->renderer->commentKey($comment)][] = $comment;
            $byBody[(string) $comment->body_hash][] = $comment;
        }

        $resolvedCauses = ReviewComment::query()
            ->where('pull_request_id', $pullRequest->id)
            ->where('status', ReviewCommentStatus::Resolved)
            ->whereNotNull('cause_hash')
            ->pluck('cause_hash')
            ->flip();

        $claimed = [];
        $matched = [];
        $new = [];
        $suppressed = [];

        foreach ($findings as $finding) {
            $cause = $this->renderer->findingCause($finding);
            $comment = $this->takeIndexed($byCause, $cause, $claimed)
                ?? $this->takeIndexed($byKey, $this->renderer->findingKey($finding), $claimed)
                ?? $this->takeIndexed($byBody, $this->renderer->hashBody($this->renderer->findingDetail($finding)), $claimed);

            if ($comment instanceof ReviewComment) {
                $matched[] = [$comment, $finding];

                continue;
            }
            if ($resolvedCauses->has($cause)) {
                $suppressed[] = $finding;

                continue;
            }
            $new[] = $finding;
        }

        $resolved = $active->reject(fn (ReviewComment $comment): bool => isset($claimed[$comment->id]))->values();

        return ['matched' => $matched, 'new' => $new, 'resolved' => $resolved, 'suppressed' => $suppressed];
    }

    /**
     * @param  array<string, array<int, ReviewComment>>  $index
     * @param  array<int, bool>  $claimed
     */
    private function takeIndexed(array &$index, ?string $key, array &$claimed): ?ReviewComment
    {
        if ($key === null || $key === '' || empty($index[$key])) {
            return null;
        }
        $comment = array_shift($index[$key]);
        if (isset($claimed[$comment->id])) {
            return $this->takeIndexed($index, $key, $claimed);
        }
        $claimed[$comment->id] = true;

        return $comment;
    }

    /**
     * @param  array{
     *     matched: array<int, array{0: ReviewComment, 1: array<string, mixed>}>,
     *     new: array<int, array<string, mixed>>,
     *     resolved: Collection<int, ReviewComment>,
     *     suppressed: array<int, array<string, mixed>>
     * }  $diff
     */
    public function applyUpdate(PullRequest $pullRequest, array $diff, ?ReviewRun $run): void
    {
        foreach ($diff['matched'] as [$comment, $finding]) {
            $comment->update([
                'review_run_id' => $run?->id,
                'path' => (string) ($finding['path'] ?? $comment->path),
                'line' => (int) ($finding['line'] ?? $comment->line),
                'body_hash' => $this->renderer->hashBody($this->renderer->findingDetail($finding)),
                'cause_hash' => $this->renderer->findingCause($finding),
                'title' => $this->renderer->findingTitle($finding),
                'commit_sha' => (string) $pullRequest->head_sha,
            ]);
        }
        foreach ($diff['new'] as $finding) {
            $this->createFindingComment($pullRequest, $finding, $run);
        }
        foreach ($diff['resolved'] as $comment) {
            $comment->update(['status' => ReviewCommentStatus::Resolved]);
        }
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    public function createFindingComment(PullRequest $pullRequest, array $finding, ?ReviewRun $run): ReviewComment
    {
        return ReviewComment::create([
            'pull_request_id' => $pullRequest->id,
            'review_run_id' => $run?->id,
            'github_comment_id' => null,
            'path' => (string) ($finding['path'] ?? ''),
            'line' => (int) ($finding['line'] ?? 0),
            'body_hash' => $this->renderer->hashBody($this->renderer->findingDetail($finding)),
            'cause_hash' => $this->renderer->findingCause($finding),
            'title' => $this->renderer->findingTitle($finding),
            'commit_sha' => (string) $pullRequest->head_sha,
            'status' => ReviewCommentStatus::Active,
        ]);
    }
}
