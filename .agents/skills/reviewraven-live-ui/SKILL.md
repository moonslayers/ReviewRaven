---
name: reviewraven-live-ui
description: Use when building or polishing ReviewRaven Livewire screens needing auto-refresh, status badges, skeletons or shared date/cost formatting.
license: MIT
---

# ReviewRaven live UI

Project UI layer: Livewire single-file pages (`⚡index.blade.php`), Blade primitives, conditional polling.

## Mental model

Visible conditional poll + island + primitives.

- Poll only while data can change: `@if ($this->hasLive) wire:poll.5s.visible @endif` on the container.
- Wrap the polling region in `@island(name: '...', always: true)` so updates re-render only that subtree.
- Render with `x-ui.*` / `x-format.*`, never ad-hoc markup.

## Entry points

- `resources/views/pages/*/⚡index.blade.php` (dashboard, repositories, github-connections, review-history)
- `resources/views/components/ui/`: `status-badge`, `skeleton-card`, `skeleton-table`, `loading`, `empty-state`, `stat-card`, `page-header`, `section`
- `resources/views/components/format/`: `date`, `time-ago`, `duration`, `cost`, `tokens`
- `app/Support/DateParser.php` normalizes mixed date values to Carbon
- `docs/ui.md` full primitive catalog (deep dive)

## Rules

- `hasLive*` computed property uses a DB `exists()` across all rows, never the paginated collection: a live row off-page still counts.
- Authorize in mount/save: `$this->authorize('view'/'update', $model)` consistent with repositories/ai-providers/github-connections/review-history.
- Unwrap BackedEnum ->value in status-badge and ai-providers type before render.
- Fixed literal interval under the condition; never interpolate (`wire:poll.{{ $interval }}s`): the node remounts on change.
- Stable `wire:key` per row (`repository-{{ $id }}`, `run-{{ $id }}`), never `:key`.
- Keep search, filters and modals outside the island so typing doesn't re-render on each poll.
- Header indicator derives from the same flag: `Live · every 5 s` / `Idle · updates paused`.

## Pitfalls

- Dynamic poll interval remounts the component and drops state.
- Inverted `hasLive` logic: poll runs when idle, or stops when live.
- `:key` is a Livewire prop; DOM diffing needs `wire:key`.

## Run detail modal (review-history)
- Trigger `Ver detalle` / row click sets `selectedId` and opens `flux:modal name="run-detail"`.
- Query run with `whereHas('connection', fn => where('user_id', auth()->id()))`; `$this->authorize('update', $run)` (same as rerun).
- Modal stays outside the polling island; `wire:key="run-{{ $run->id }}"` stable.
- Poll stays conditional `hasActiveRuns` at 10s, visible, fixed literal; filters outside.
- Content: status-badge; repo+PR+link; provider+model; head_sha; started/finished+duration; tokens/cost via x-format; github_review_id; full error in `whitespace-pre-wrap break-words` scrollable block + summary if present.
