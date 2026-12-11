---
name: reviewraven-prompt
description: "Use when editing review body, Guide table or global prompt. Covers vN format, Guide table, details sections, per-file focus and extra instructions."
license: MIT
---

# ReviewRaven prompt and body

The model returns JSON; compose/render live in `Reviews/{ReviewMarkdownRenderer,ReviewCommentStore,GitHubReviewClient}`. `ReviewPublisher::composeBody` renders it into one markdown body, updated in place.

## Mental model

- The prompt lives in `ReviewRavenPrompt::PROMPT` and is versioned by `ReviewRavenPrompt::VERSION`.
- Body header: `vN` + UTC date + short SHA + actionable count.
- Guide table: effort dots, relevant tests, security, score (plus optional ticket and issues).
- Findings render as `<details>` under Outside / Duplicate / Minor / Nitpick, or as per-file focus areas with a Proposed fix.
- One global prompt block at the end, hidden when nothing is actionable.

## Entry points

- `app/Services/AI/ReviewRavenPrompt.php` (`PROMPT`, `VERSION`, `agentDefaults`, `system`)
- `app/Services/ReviewPublisher.php` (`composeBody`, `renderGuide`, `renderGlobalPrompt`)
- `app/Services/AI/AiReviewService.php` (`parseReviewGuide`)
- `app/Services/AI/Concerns/ChatsWithAi.php` (retry transitorio `shouldRetry`, timeout por deadline `timeoutFor`, gate overflow `isContextOverflow`)
- `app/Services/Reviews/ReviewMarkdownRenderer.php`, `ReviewCommentStore.php` (slicing), `GitHubReviewClient.php`
- Config: `max_findings` takes precedence over `MAX_FINDINGS` env

## References

| Read when | File |
|-----------|------|
| Changing the header, versioning or the prompt block | [`references/formato-vN.md`](references/formato-vN.md) |
| Changing Guide rows, effort dots, score or key issues | [`references/guide-tabla.md`](references/guide-tabla.md) |
| Adding user or agent-specific instructions | [`references/extra-instructions.md`](references/extra-instructions.md) |
