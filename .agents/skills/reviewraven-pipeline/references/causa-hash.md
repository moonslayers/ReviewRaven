# Cause hash and reconciliation

The cause is a finding's stable identity: `sha256(type|normalized title)` in `ReviewMarkdownRenderer::findingCause`, the single source of truth used by both `ReviewCommentStore` and `AiReviewService::dedupeFindings`. Path, line and body are excluded, so a moved or reindented finding keeps its cause. Titles are lowercased and stripped of punctuation and symbols.

## Prepare (before publishing)

`prepareFindings` sorts by severity, then keeps the first finding per cause and per `path:line` key, and caps at `ReviewRavenPrompt::MAX_FINDINGS` (20). Duplicates never reach the body.

## Reconcile (on update)

`diffAgainstActive` matches each finding against active comments, in priority order:

1. `cause_hash`
2. `path:line` key
3. `body_hash`

A finding whose cause already exists as a resolved comment is suppressed, never reopened. Unclaimed active comments become `resolved`.

## Persist

`applyUpdate` refreshes matched comments (path, line, body hash, cause hash, title, commit SHA), creates new ones with `status = active`, and marks resolved ones `status = resolved`. `createFindingComment` stores both hashes on first publication.

## Rules

- Never key identity on line numbers: edits shift them.
- A comment without `cause_hash` is legacy; it still matches by key or body hash.
- Do not reopen resolved causes. If the same cause is truly back, it is a new finding only after the old one is gone.
- Changing the normalization changes every hash. Treat it as a migration, not a tweak.
