# Context overflow and chunking

Overflow handling is deterministic: detect it, compact once, then chunk. Never retry the same overflowing prompt.

## Detection

`ChatsWithAi::isContextOverflow` (`app/Services/AI/Concerns/ChatsWithAi.php:12`) delegates to `isContextOverflowError` (`:17`):

- `413` is always overflow (`:25`).
- Wording such as "context length", "too many tokens" or "prompt is too long" in the message or body matches (`:30-45`).
- `400`/`422` with token, context, length or long wording also matches (`:47`).
- Rate-limit wording is excluded (`:39`).

The caps that bound prompts live in [`incremental.md`](incremental.md) (Caps). This file covers what happens when a prompt still overflows.

## Fail-fast, not retry

`shouldRetry` (`ChatsWithAi.php:135`) retries only connection errors, `429` and `5xx`. An overflow is a deterministic `4xx`, so `Http::retry` never burns the deadline on it.

`timeoutFor` (`ChatsWithAi.php:155`) caps each call at `ai_call_timeout` (`config/reviewraven.php:13`) and at the remaining deadline; it throws "AI deadline exceeded" once the deadline is gone (`:161-163`).

## Flow: review → compact once → chunked → exhausted

`AiReviewService::review` (`app/Services/AI/AiReviewService.php:95`):

1. Creates one deadline (`:97`). If the full diff already exceeds `context_max_full_diff_chars`, it goes straight to chunked (`:101-109`).
2. Otherwise `reviewWithContext` (`:131`). On overflow, `$compacted` (`:148`) allows exactly one compaction: `ContextCompactor::summarize` (`:181`) then `compactionMessages` (`:182`), and the iteration is retried (`:184`). A second overflow rethrows (`:189`).
3. `review` catches that overflow once and switches to `reviewChunked` (`:114-124`).

`ReviewPullRequestJob` (`app/Jobs/ReviewPullRequestJob.php`) closes the contract: an overflow that survives compaction and chunking is logged and rethrown as `CONTEXT_OVERFLOW_EXHAUSTED` (`:183-190`). The throw escapes the provider loop (`:90`), so a deterministic overflow never falls back to another provider.

## Chunking

`reviewChunked` (`AiReviewService.php:244`) splits with `splitDiff` (`:248`):

- `splitDiffByFile` (`:486`) cuts on `diff --git` boundaries.
- Files are grouped up to the chunk budget (`:402-406`).
- A file over budget is split by hunks (`splitOversizedFile`, `:395`, `:421`), repeating its header on every piece (`:440-465`); a header-only or tiny-budget file falls back to `sliceByChars` (`:437`, `:443`, `:471`).
- `chunkBudget` (`:363`) is `context_chunk_max_chars`, or `context_max_full_diff_chars` when it is `0`.

Each chunk runs through `reviewWithContext` (`:300`). A failed chunk is logged and skipped (`:301-312`); if every chunk failed, the last overflow becomes "CONTEXT_OVERFLOW after chunking" (`:335-342`), otherwise findings are deduped by cause (`:344`).

## Deadline and partial result

Before each chunk, `reviewChunked` checks the global deadline (`deadlineReached`, `:274`, `:535`), `context_max_chunks` (`:279`) and `context_max_total_chars` (`:284`). Hitting any one stops the loop and marks `partial` with `partial_reason` = `deadline`, `max_chunks` or `max_chars` (`:275-287`). Chunks already reviewed are still returned and published.

The result carries `meta`: `chunked`, `chunks`, `completed_chunks`, `partial`, `partial_reason` (`:353-359`).

## Anchor tests

`tests/Feature/ReviewContextOverflowTest.php`: compacts then completes (`:69`), chunks instead of truncating (`:124`), groups small files (`:176`), splits one oversized file (`:206`), keeps a partial result when a chunk fails (`:235`), dedupes findings across chunks (`:263`), detects `400`/`422` but not `429` (`:294`), stops at the global deadline (`:310`).

## Rules

- Compact at most once per review; a second overflow means the prompt is still too big, not that compaction should repeat.
- Do not retry an overflow: it is deterministic.
- Do not fall back to another provider on overflow; the job aborts with `CONTEXT_OVERFLOW_EXHAUSTED`.
- A partial review is a success: publish what was reviewed instead of failing the run.
- Change chunking only with its anchor tests; `splitDiff` must never emit an unbounded prompt.

## JSON robustness

OpenAI branch: use `response_format = json_object` plus `max_tokens`. On parse failure, log `finish_reason` and the length/start of the raw response, then fall back to `reviewChunked`. `ReviewPullRequestJob` defaults to `tries = 2`.
