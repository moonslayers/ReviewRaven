# Troubleshooting

## Database

- Use `php artisan migrate`. Never `migrate:fresh` on a real database: it drops all tables.
- Check schema first with the Boost `database-schema` tool.

## Queues

- Start workers with `php artisan queue:work --queue=polling,reviews`. One queue only means half the pipeline never runs.
- Polling works but no reviews: the `reviews` queue has no worker.
- Reviews work but nothing new appears: the `polling` queue or the scheduler is down.

## Scheduler

- `php artisan schedule:run` in cron, or `php artisan schedule:work` locally. No scheduler, no polling.
- The command is `withoutOverlapping`; a stuck run blocks the next minute.

## Stuck or duplicated work

- `PollRepositoryJob` and `ReviewPullRequestJob` are `ShouldBeUnique`. A stale unique lock blocks redispatch until it expires (`uniqueFor = 600` on reviews).
- `claimRun` reclaims runs older than `timeout + 60` and refuses a fresh concurrent run. A `running` status with no worker usually means a crashed worker.
- Both jobs take a cache lock in addition to the unique lock; a leftover lock delays work for its TTL.

## Legacy data

- Comments created before `cause_hash` existed have it null. They match by path:line or body hash and display as `legacy` in the prompt.
- Do not backfill hashes from a different normalization; wait until the comment is next matched and refreshed.

## Rate limits

- A repository paused by `paused_until` is skipped by the scheduler. Inspect `last_error` and `paused_until` before assuming a bug.
