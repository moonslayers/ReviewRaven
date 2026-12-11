@props([
    'label' => null,
    'inline' => false,
])

@php
    $label ??= __('Loading…');
    $iconClasses = 'animate-spin text-zinc-400 dark:text-zinc-500 '.($inline ? 'size-4' : 'size-6');
@endphp

<div {{ $attributes->class([
    'text-zinc-500 dark:text-zinc-400',
    'inline-flex items-center gap-2 text-sm' => $inline,
    'flex flex-col items-center justify-center gap-3 py-12' => ! $inline,
]) }} role="status" aria-live="polite">
    <flux:icon name="arrow-path" :class="$iconClasses" />

    <span @class(['text-sm' => ! $inline])>{{ $label }}</span>
</div>
