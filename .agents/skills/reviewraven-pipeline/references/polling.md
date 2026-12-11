# Polling

`PollRepositoryJob` (`app/Jobs/PollRepositoryJob.php`) is the only entry into the pipeline.

## Flow

1. `routes/console.php` runs every minute (`withoutOverlapping`). It selects active, unpaused repositories whose `last_polled_at` is older than `poll_interval_minutes`, then dispatches `PollRepositoryJob` on the `polling` queue.
2. The job is `ShouldBeUnique` keyed by `repositoryId`, with `tries = 3` and `timeout = 60`.
3. A cache lock `poll:repository:{id}` (120s) guards the HTTP call. A second worker returns immediately.
4. `GET /repos/{owner}/{repo}/pulls?state=open&sort=updated` sends `If-None-Match: pulls_etag` when one is stored.

## Responses

- `304 Not Modified`: touch `last_polled_at`, clear `last_error`, stop.
- `403`/`429`: pause until `Retry-After`, else `X-RateLimit-Reset`, else +10 minutes. Record `last_error`.
- Other non-2xx: store `last_error`, keep polling later.
- `X-RateLimit-Remaining < 500`: pause early to avoid burning the budget.
- Success: persist the new `ETag`, upsert open PRs by `(repository_id, number)`, then dispatch reviews.

## Review dispatch

For each PR: skip drafts, skip when `head_sha` is missing or equals `last_reviewed_sha`, then dispatch `ReviewPullRequestJob` on the `reviews` queue. No dedupe here: the review job owns it.

## Rules

- Keep the ETag. Dropping it re-fetches every PR every minute and hits the rate limit.
- Never dispatch reviews inline; always queue them.
- `failed()` writes the error back to the repository row.
