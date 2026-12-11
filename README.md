# ReviewRaven

> Code reviews that read like a senior engineer wrote them.

![ReviewRaven promo](docs/assets/reviewraven-promo.gif)

Self-hosted AI reviewer for GitHub pull requests. Connect a repo, add your AI
provider, and ReviewRaven reviews PRs, ranks findings by severity, and publishes
feedback as inline comments — right on the changed lines.

[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel)](https://laravel.com)
[![Livewire](https://img.shields.io/badge/Livewire-4-4e1d95)](https://livewire.laravel.com)
[![PHP](https://img.shields.io/badge/PHP-8.3+-777BB4?logo=php)](https://www.php.net)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE.md)

## Why ReviewRaven?

- **Severity aware** — findings are ranked (`error` / `warning` / `info`) so the
  important ones never get lost in the noise.
- **Inline comments** — feedback lands directly on the changed lines of the PR,
  plus a summary comment with the full report.
- **Talk to the review** — `/help`, `/update`, `/ask <question>` commands,
  posted as the first line of a PR comment. See [docs/commands.md](docs/commands.md).
- **Your provider, your rules** — OpenAI, Anthropic, Ollama (local), or any
  OpenAI/Anthropic-compatible endpoint. Teach the reviewer your conventions via
  Agent Settings.
- **Live dashboard** — active repos, run history, token usage and cost estimates,
  auto-refreshing while runs are in progress.
- **Self-hosted** — your code, your keys, your data. Laravel + Livewire, SQLite
  friendly.

## How it works

1. A scheduler polls connected repositories **every minute** for new commits and
   new PR comments (`poll-repositories`, `poll-pr-commands`).
2. New commits trigger a review job on the `reviews` queue: diff + context are
   compacted, sent to your AI provider, and findings are stored as review runs.
3. Findings are published to GitHub as inline review comments + a summary, with
   severity badges and cost/token tracking.
4. Anyone with write access can run `/update` to force a re-review or
   `/ask …` to question the diff; answers arrive as replies quoting the original
   comment.

## Quickstart

Requirements: PHP 8.3+, Composer, Node 20+, SQLite (default) or MySQL/Postgres.

```bash
composer setup          # install, key, migrate
npm install && npm run build
composer run dev        # app + queues (polling, reviews, default)
```

Queues and scheduler (production):

```bash
php artisan queue:work --queue=polling,reviews,default
php artisan schedule:run   # every minute (or schedule:work)
```

Then open the app and, in order:

1. **AI Providers** — add a provider (`openai`, `anthropic`, `ollama`,
   `openai_compatible`, `anthropic_compatible`, `custom`) with base URL, API key
   and model. Test it from the UI.
2. **GitHub connections** — add a classic PAT with `repo` scope (validated on
   save), then sync to import your repositories.
3. **Repositories** — toggle polling per repo, set `auto-review` (inherit global,
   on, or off).
4. **Agent Settings** — default model/prompt, max findings, thread context, and
   `allowed_command_users` (empty = anyone with write access).

## PR commands

| Command | What it does |
|---|---|
| `/help` | Replies with the available commands |
| `/update` | Forces a fresh review (even with auto-review OFF) |
| `/ask <question>` | Answers a question about the PR, quoting your comment |

Details: auto-review inheritance, permissions, and polling notes live in
[docs/commands.md](docs/commands.md). UI conventions in [docs/ui.md](docs/ui.md).

## Project layout

```
app/Services/AI/        AI providers, review pipeline, prompt, ask service
app/Services/GitHub/    API client, comments, connection/token handling
app/Services/Reviews/   publishing + markdown rendering
app/Services/Commands/  /help /update /ask parsing & handlers
app/Jobs/               PollRepositoryJob, PollPrCommandsJob, ReviewPullRequestJob
app/Models/             Repository, PullRequest, ReviewRun, ReviewComment, …
resources/views/pages/  Livewire pages: dashboard, repositories, review-history, …
routes/console.php      every-minute polling schedule
```

## Development

```bash
php artisan test --compact   # Pest suite
vendor/bin/pint --dirty      # format
vendor/bin/phpstan analyse   # static analysis (via composer types:check)
```

## Promo

The GIF above is generated, not recorded — see
[`promo/readme-promo.html`](promo/readme-promo.html) (deterministic CSS loop in
your product's dark zinc theme, fictional `acme/*` data, no secrets) and
[`promo/capture.mjs`](promo/capture.mjs) for the render recipe
(Playwright → ffmpeg palette GIF, 960×540, ~7 s loop).

## License

MIT. Issues and PRs welcome.
