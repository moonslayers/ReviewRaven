---
name: reviewraven-domain-enums
description: Use when editing ReviewRaven domain enums, model casts, enum unwrapping in Blade/Jobs/Services, AI provider type handling, or severity ranking.
---

# ReviewRaven Domain Enums

## Mental model
All 8 domain enums are string-backed (`enum Foo: string`). Models cast them; runtime code must unwrap with `->value` before Blade, DB, queue payload, or external API. Never cast enum to string implicitly.

## Routing
| Task | Read |
|---|---|
| Add/change enum case | `app/Enums/` + model cast |
| Model persistence | `app/Models/` casts |
| Badge/UI labels | status-badge component |
| AI provider branch | agent-settings/ai-providers Volt + `AiProviderType` |
| Severity ordering | `ReviewPullRequestJob::severityRank` |
| Review status flow | `AiReviewService` status handling |

## Global rules
- Enum cases are TitleCase; values are lowercase/snake/uppercase contract values.
- `AnthropicCompatible` is distinct from `Anthropic`; include in provider branches.
- Severity ranking: error > warning > info.
- Tests compare enum instances, not raw strings, unless explicitly unwrapped.

## Pitfalls
- `(string) $enum` is not the value; use `$enum->value`.
- Do not use enum as array key without `->value`.
- Missing `AnthropicCompatible` case in provider switch causes silent fallback.
- Blade receives enum? unwrap first.
- ReviewRun/PullRequest status casts differ; check model before assuming.
