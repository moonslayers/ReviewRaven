# Extra instructions

`ReviewRavenPrompt::system(AgentSetting $settings)` builds the system prompt from the single global `PROMPT`.

## Order

1. `PROMPT` (the one global template).
2. `## Additional reviewer instructions`: the user's `extra_instructions`, when non-empty.
3. `## Runtime settings`: language, minimum severity, maximum findings, `read_file` limit.

The wrapper text tells the model to treat extra instructions as additional review rules (skip a path, apply a repo convention) and explicitly that they never change the JSON contract or the published body structure.

## Rules

- There is one global prompt. Do not fork per-repository prompts; use `extra_instructions` for the delta.
- Keep extra instructions additive. Anything that changes the output contract belongs in `PROMPT` and `VERSION`.
- `agentDefaults` seeds new `AgentSetting` rows (`instructions`, `min_severity`, `max_inline_comments`, `ignored_paths`, `review_event`, `language`). Adding a key there needs a matching column.
- Severity and ignored-path filtering happen in `ReviewPullRequestJob`, not in the prompt. The prompt only guides; the job enforces.
- The runtime settings block is generated, never duplicated in `PROMPT`.
