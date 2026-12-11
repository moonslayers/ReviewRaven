@props([
    'label',
    'value',
    'hint' => null,
    'icon' => null,
])

<flux:card {{ $attributes->class('flex items-start justify-between gap-4') }}>
    <div class="min-w-0 space-y-1">
        <flux:text size="sm">{{ $label }}</flux:text>

        <div class="truncate text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
            {{ $value }}
        </div>

        @if ($hint)
            <flux:text size="sm" variant="subtle">{{ $hint }}</flux:text>
        @endif
    </div>

    @if ($icon)
        <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">
            <flux:icon :name="$icon" class="size-5" />
        </div>
    @endif
</flux:card>
