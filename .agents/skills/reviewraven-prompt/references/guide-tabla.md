# Guide table

`ReviewPublisher::renderGuide` turns the `guide` array into the PR Reviewer Guide.

## Rows

| Row | Source | Rendering |
|-----|--------|-----------|
| ⏱️ Estimated effort | `estimated_effort` (1-5) | `effortDots`: filled 🔵 + empty ⚪ + `(n/5)`; `—` if not numeric |
| 🧪 Relevant tests | `relevant_tests` | `yesNo`: ✅ Yes for yes/y/true/1/si/sí, else No |
| 🔒 Security concerns | `security_concerns` | `securityCell`: ✅ No when empty/no/none/nil/false, else ⚠️ text |
| 🎯 Score | `score` (0-100) | `scoreCell`: clamped integer + `/100`; `—` if not numeric |
| 🎫 Ticket compliance | `ticket_compliance` | only when non-empty |
| 🧩 Possible issues | `possible_issues` | only when non-empty |

Cells are flattened to one line, `|` escaped and limited to 180 chars.

## Key issues

`key_issues_to_review` renders as `**🔑 Key issues to review**`, at most 5 entries. Each accepts an array (`path` or `relevant_file`, `line`, `title` or `issue_header`, `why` or `issue_content`) or a plain string.

## Structured data

`renderStructuredData` mirrors the guide as YAML inside `<details>`, plus `findings: {count}`. Skip when the guide is empty.

## Rules

- The table is markdown, never raw YAML in the body.
- Clamp effort to 1-5 and score to 0-100 here; the prompt also asks for valid ranges, but never trust the model.
- Keep the effort dots as five total (blue + white).
