# ReviewRaven PR Commands

ReviewRaven polls PR comments every minute and reacts to slash commands posted as the **first line** of a comment.

## Commands

| Command | Description |
|---|---|
| `/help` | Show available commands |
| `/update` | Force a new review (bypasses auto-review OFF) |
| `/ask <question>` | Ask a question about the PR |

## Auto-review flags

- `auto_review` can be set per repository or globally (user settings).
- When auto-review is OFF, reviews are not triggered automatically on new commits.
- Use `/update` to force a review regardless of the auto-review flag.

## Polling

- Thread context is capped at 8000 chars (last 8000). Quoted original comment is truncated to 500 chars.

- `PollPrCommandsJob` runs every minute via the scheduler.
- Only comments whose first line matches a known command are processed.
- Bot-authored comments are ignored.

## Allowed command users

- `allowed_command_users` in Agent Settings (json array of GitHub logins, lowercased, no @).
- Empty/null = anyone with write access (OWNER/MEMBER/COLLABORATOR).
- Example: `["octocat", "another-user"]`.

## Permissions

- Commands are processed for PRs in repositories connected by the authenticated user.
- Collaborators with write access to the connected repository can post commands; open/public PRs from forks are supported when the repository owner matches the connected account.
- GitHub token from the repository's connection is used for API calls.
- Enforcement: author_association must be OWNER/MEMBER/COLLABORATOR and collaborator permission must be write/maintain/admin (verified via GitHub API, cached 5 min). Empty allowlist = anyone with write access. Unauthorized comments are silently marked processed (no reaction/reply/cost).

## Inherited / Override

- `auto_review_on_update` per repository can be `null` (inherit global), `true`, or `false`.
- When `null`, the repository inherits the global `auto_review` setting from the user's Agent Settings.
- Toggling auto-review in the UI resets to `null` when the new value matches the global default.

## Quote example (/ask)

When `/ask` is used, the reply starts with a markdown blockquote of the original comment:

```
> @username ([#12345](https://github.com/owner/repo/issues/1#issuecomment-12345)):
> original question text (truncated to 500 chars)…

<answer>
```

## Examples

```
/help
```

```
/update
```

```
/ask What does this change do to the auth flow?
```
