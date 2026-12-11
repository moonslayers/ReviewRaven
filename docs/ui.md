# UI primitives

Shared Blade components under `resources/views/components/ui` and
`resources/views/components/format`. Prefer them over ad-hoc markup so spacing,
dark mode, and empty/loading states stay consistent.

## Layout and structure

### `x-ui.page-header`

Page title, description, and an optional actions slot. Use once at the top of a
page-level Livewire view.

```blade
<x-ui.page-header :title="__('Repositories')" :description="__('Monitor polling.')">
    <x-slot:actions>
        <flux:button icon="plus">{{ __('Import') }}</flux:button>
    </x-slot:actions>
</x-ui.page-header>
```

### `x-ui.section`

Groups related content with a heading, description, and actions slot. Use inside
a page, one per visual block.

```blade
<x-ui.section :title="__('Connections')" :description="__('Refreshes automatically.')">
    ...
</x-ui.section>
```

### `x-ui.stat-card`

Compact metric card for dashboards. Requires `label` and `value`; `hint` and
`icon` are optional.

```blade
<x-ui.stat-card :label="__('Active repositories')" :value="4" :hint="__('Polling')" icon="folder-git-2" />
```

## Status and feedback

### `x-ui.status-badge`

Colored badge for a known status string (`pending`, `running`, `completed`,
`failed`, `paused`, `active`, `inactive`). Pass `label` to override the text and
`dot` to hide the dot.

```blade
<x-ui.status-badge :status="$run->status" />
```

### `x-ui.empty-state`

Dashed placeholder for empty lists. Use when a query returns no rows, with
`compact` inside tables. The default slot holds optional call-to-action buttons.

```blade
<x-ui.empty-state icon="inbox" :title="__('No runs yet')" :description="__('Runs will appear here.')" />
```

### `x-ui.loading`

Spinner with an accessible label. `inline` renders the compact row variant used
next to buttons and headers.

```blade
<x-ui.loading inline wire:loading.delay.short wire:target="$refresh" :label="__('Updating…')" />
```

### `x-ui.skeleton-card`

Card-shaped placeholder for content still loading. `lines` controls the number
of text rows.

```blade
<x-ui.skeleton-card :lines="2" />
```

### `x-ui.skeleton-table`

Table-shaped placeholder for lists and tables. `rows`, `columns`, and `header`
control the shape.

```blade
<x-ui.skeleton-table :rows="6" :columns="6" :header="false" />
```

## Formatting

All format components render an em dash (`—`) for null or blank values and pass
extra attributes through to the root element.

### `x-format.date`

Absolute date. `format` accepts any PHP date format.

```blade
<x-format.date :value="$run->started_at" format="M j, Y" />
```

### `x-format.time-ago`

Relative time (`diffForHumans`). Set `short` for the abbreviated form.

```blade
<x-format.time-ago :value="$repository->last_polled_at" />
```

### `x-format.duration`

Elapsed time between `from` and `to` (`to` defaults to now, so it also renders a
running duration). Output is compact: `45s`, `1m 30s`, `2h 5m`.

```blade
<x-format.duration :from="$run->started_at" :to="$run->finished_at" />
```

### `x-format.tokens`

Abbreviates token counts (`950`, `12.3k`, `2M`). Pass `input` and optionally
`output`; the title attribute keeps the full numbers.

```blade
<x-format.tokens :input="$run->tokens_in" :output="$run->tokens_out" />
```

### `x-format.cost`

Currency amount with adaptive precision for tiny values and at least two
decimals otherwise. `currency` defaults to `$`.

```blade
<x-format.cost :value="$run->cost_estimate" />
```
