---
name: reviewraven-commands
description: "Use when handling PR issue-comment commands /help, /update, /ask in ReviewRaven: polling, auth/allowlist, eyes, quote replies, forced reviews and /ask context."
license: MIT
---

# ReviewRaven PR commands

Issue-comment commands on PRs: `/help`, `/update`, `/ask`. Polls comments, authorizes, reacts, replies.

## Mental model

- Poll: `PollPrCommandsJob` (queue `polling`) scans PR issue comments since stored `since_id` per PR.
- Parse: `CommandParser` extracts command + args from comment body.
- State: `PrCommandState` (composite key repo+pr) tracks `since_id`, `paused_until`, last run.
- Auth: allowlist/author check; unauthorized → silent (no eyes, no reply).
- Eyes: authorized command → add 👀 reaction; failures silent.
- `/update`: forces a review run (uniqueId bypass) via `ReviewPullRequestJob`.
- `/ask`: builds context via `AiAskService`, replies as quote reply (500-char quote, 8000-char thread cap).
- Rate limit: `paused_until` pauses polling for that PR.

## Entry points

- `app/Jobs/PollPrCommandsJob.php` (queue `polling`, `ShouldBeUnique`)
- `app/Services/Commands/CommandParser.php`
- `app/Services/Commands/CommandStateService.php`
- `app/Services/GitHub/GitHubCommentService.php`
- `app/Services/AI/AiAskService.php`
- `app/Models/PrCommandState.php`
- `app/Models/ReviewRun.php`

## Pitfalls

- Composite key (repo+pr) on `PrCommandState`; never key by PR alone.
- `[]` (empty args) means "all files" for `/ask` scope.
- Unauthorized commands: no eyes, no reply (silent).
- Thread cap 8000 chars; quote reply cap 500 chars.
- `/update` forces review (bypasses uniqueId dedupe); normal runs dedupe.
- Rate-limited PRs set `paused_until`; respect it, don't poll.
- `since_id` cursor: only process newer comments; reset carefully.
- Locks: job-level `ShouldBeUnique` + atomic claim; don't dispatch duplicates.