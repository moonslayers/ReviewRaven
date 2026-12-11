# Incremental context

`AiReviewService::buildContext` (`app/Services/AI/AiReviewService.php`) assembles a `ReviewContext`; `ReviewContext::toPrompt` renders it.

## Inputs

- Full diff: compare `default_branch..head_sha`; if empty, fall back to the PR diff endpoint.
- Incremental diff: compare `last_reviewed_sha..head_sha`, only when the last SHA exists and differs from head.
- Previous findings: active `ReviewComment` rows, ordered by id, capped at `context_max_previous_findings` (50), exposing `cause_hash`, `title`, `path`, `line`, `status`.

## Caps (config/reviewraven.php)

- `context_max_full_diff_chars` (150000): over this, review switches to chunked.
- `context_max_incremental_diff_chars` (60000)
- `context_max_previous_findings` (50)
- `context_chunk_max_chars` (0 = use `context_max_full_diff_chars`): per-chunk budget. Files are grouped up to it; a single oversized file is split by hunks/lines with its header repeated. Split details in [`overflow.md`](overflow.md).
- `context_max_chunks` (25), `context_max_total_chars` (400000): hard stops for chunked review. When hit, the chunks already reviewed are published as a partial review.
- `context_compaction_input_chars` (20000), `context_compaction_message_chars` (2000): bound the compaction transcript.
- `context_compaction_tail_chars` (8000): after compaction only small trailing messages survive; the full diff is never re-injected.

`limitContext` truncates with an explicit marker. Never raise the caps blindly: they bound prompt size and cost.

## Deadline and chunking

`AiReviewService::review` creates one deadline (`ai_deadline_seconds`, 540) and passes it to `reviewChunked`, `reviewWithContext`, `ContextCompactor::summarize` and every `chat`. `timeoutFor` caps each HTTP timeout at `ai_call_timeout` (300) and at the remaining time, and throws once the deadline is gone. `deadlineReached` stops chunked review before the next chunk; the partial aggregate comes back with `partial_reason = deadline` (also `max_chunks` / `max_chars`).

Overflow contract: full context first, compact at most once, then chunked. If chunking also overflows, the job throws `CONTEXT_OVERFLOW_EXHAUSTED` and does not fall back to another provider. HTTP retries (`http_retries`) only apply to 429, 5xx and connection errors; an overflow is deterministic and fails fast. Flow, detection and evidence: [`overflow.md`](overflow.md).

## Prompt blocks

`toPrompt` emits, in order: `PR #n`, FULL DIFF, INCREMENTAL DIFF (or an explicit "not available" note), PREVIOUS FINDINGS. A legacy finding without `cause_hash` prints `legacy` in place of the short hash.

## Rules

- The full diff is the source of truth; the incremental diff only highlights movement and reindentation.
- Previous findings are advisory: the model must re-emit a still-valid one exactly once and drop stale ones.
- Change `last_reviewed_sha` only after a successful publication, otherwise the next run loses its incremental range.
