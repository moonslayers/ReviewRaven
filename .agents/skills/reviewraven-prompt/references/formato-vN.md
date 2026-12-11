# Body format vN

`ReviewPublisher::composeBody` builds the single review body. It is created once and updated in place.

## Header

```
## 🐦‍⬛ Review Raven · Versión v{N}

> `{sha7}` · {YYYY-MM-DD HH:MM} UTC · Accionables {N}
```

- `sha7` is the first seven characters of `head_sha`.
- The timestamp is UTC (`now()->utc()`).
- `Accionables` is the number of findings in the body.

## Version

`reserveVersion` locks the pull request row and takes `max(isUpdate ? 2 : 1, review_version + 1)`. Versions never repeat or go backwards. A failed publication leaves a gap; that is expected.

## Sections, in order

1. Summary, when non-empty.
2. Guide table.
3. Change set (`### 🔁 Cambios desde v{prev}`: new, persistent, resolved) on updates only.
4. `#### 🎯 Recommended focus areas`, grouped per file as `<details>`, each finding with a nested `🛠️ Proposed fix` when a suggestion exists.
5. Outside / Duplicate / Minor / Nitpick sections, each in `<details>`.
6. Structured data block (YAML in `<details>`).
7. Global prompt, only when at least one finding remains.

## Pass reviews

A clean review has no findings: the global prompt is omitted (nothing to fix), and the sections render empty. Do not print an empty prompt block.

## Limits

- Body is capped at 60000 characters (`MAX_BODY_LENGTH`). `fitBody` drops the lowest-severity findings until it fits.
- Keep the format stable: tests and users depend on the header and section titles.
