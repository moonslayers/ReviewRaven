@props([
    'icon' => 'inbox',
    'title' => null,
    'description' => null,
    'compact' => false,
])

@php
    $iconBoxClasses = 'flex shrink-0 items-center justify-center rounded-full bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400 '.($compact ? 'size-9' : 'size-11');
    $iconClasses = $compact ? 'size-4' : 'size-5';
@endphp

<div {{ $attributes->class([
    'flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-200 text-center dark:border-zinc-700',
    'gap-3 px-6 py-8' => $compact,
    'gap-4 px-6 py-14' => ! $compact,
]) }}>
    <div class="{{ $iconBoxClasses }}">
        <flux:icon :name="$icon" :class="$iconClasses" />
    </div>

    @if ($title || $description)
        <div class="space-y-1">
            @if ($title)
                <flux:heading size="lg">{{ $title }}</flux:heading>
            @endif

            @if ($description)
                <flux:text class="mx-auto max-w-md">{{ $description }}</flux:text>
            @endif
        </div>
    @endif

    @if (! $slot->isEmpty())
        <div class="flex flex-wrap items-center justify-center gap-2 pt-1">
            {{ $slot }}
        </div>
    @endif
</div>
