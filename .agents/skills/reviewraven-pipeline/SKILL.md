---
name: reviewraven-pipeline
description: "Use when touching polling, review jobs, versioned principal or cause dedupe. Covers ETag polling, queue flow, incremental context and cause_hash reconciliation."
license: MIT
---

# ReviewRaven pipeline

PRs flow: poll, queued review, one updatable GitHub review. Findings reconcile by root cause, not line.

## Mental model

- Poll: `PollRepositoryJob` hits GitHub `/pulls` with the stored ETag.
- Review: `ReviewPullRequestJob` builds context, calls the AI, publishes once.
- Publish: `ReviewPublisher` creates the review (`publishInitial`) or updates the same canonical one (`publishUpdate`, PUT by `github_review_id`).
- Context: `ReviewContext` carries full diff, incremental diff and previous findings.

## Entry points

- `app/Jobs/PollRepositoryJob.php` (queue `polling`, `ShouldBeUnique`)
- `app/Jobs/PollPrCommandsJob.php` (queue `polling`, `ShouldBeUnique`) — PR issue-comment commands; method injection native in `handle`
- `app/Jobs/ReviewPullRequestJob.php` (queue `reviews`, `ShouldBeUniqueUntilProcessing`, atomic claim; supports force flag)
- `app/Services/ReviewPublisher.php` (`publishInitial` / `publishUpdate`)
- `app/Models/PrCommandState.php` (composite repo+pr key, since_id, paused_until)
- `app/Services/AI/ReviewContext.php`, `AiReviewService::buildContext`
- `app/Services/AI/ContextCompactor.php`, `AiReviewService::reviewChunked` / `splitDiff` (overflow fallback)
- `app/Services/AI/Concerns/ChatsWithAi.php` (`isContextOverflow`, `shouldRetry`, `timeoutFor`)
- `app/Models/Repository.php` (`scopePollable`)
- `app/Services/Commands/PrCommandProcessor.php` + `Help`/`Update`/`Ask` handlers
- `app/Services/GitHub/GitHubClient.php` (shared)
- `routes/console.php` (every-minute dispatch), `config/reviewraven.php` (`rate_limit_pause_minutes`)

## Pitfalls

- Use `php artisan migrate`. Never `migrate:fresh` on real data: it drops every table.
- Worker must consume both queues: `queue:work --queue=polling,reviews`. Polling-only never reviews.
- Older comments may lack `cause_hash` (legacy): falls back to path:line, then body hash.
- Dedupe lives in the job (`ShouldBeUnique` + `claimRun`), not dispatch.
- Force flag (`/update`) bypasses uniqueId dedupe to force a review run.
- Commands use `since_id` cursor + `paused_until` rate-limit; locks are job-level.

## References

| Read when | File |
|-----------|------|
| ETag, 304s, rate limits, duplicate polls | [`references/polling.md`](references/polling.md) |
| Full/incremental/previous context | [`references/incremental.md`](references/incremental.md) |
| Overflow, chunking, deadline, partial review | [`references/overflow.md`](references/overflow.md) |
| Cause identity, dedupe, comment matching | [`references/causa-hash.md`](references/causa-hash.md) |
| Jobs not running, stale locks, legacy data | [`references/troubleshooting.md`](references/troubleshooting.md) |
